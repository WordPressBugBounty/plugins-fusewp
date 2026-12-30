<?php

namespace FuseWP\Core\Admin;

use FuseWP\Core\QueueManager\QueueManager;
use FuseWPVendor\PAnD as PAnD;

class BulkSyncHandler
{
    /** whether the queue table has the rule_id column: null until checked. */
    protected static $rule_column = null;

    /** a rule's last bulk sync, an option each (fusewp_bulk_sync_rule_<id>): started, total, finished (0 while running). */
    const RULES = 'fusewp_bulk_sync_rule_';

    /** set while a completed bulk sync waits for another rule's queueing to end (complete_if_held()). */
    const COMPLETION_HELD = 'fusewp_bulk_sync_completion_held';

    /** set while bulk-sync jobs queued before they carried their rule (no "ru") may still be in the queue. */
    const LEGACY_JOBS = 'fusewp_queue_legacy_bulk_jobs';

    public function __construct()
    {
        add_action('admin_init', [$this, 'handle_bulk_sync_action']);
        add_action('admin_init', [$this, 'handle_cancel_bulk_sync_action']);

        add_action('fusewp_admin_notices', [$this, 'queue_admin_notices']);

        add_action('fusewp_queued_job_handler', [$this, 'handler']);

        add_action('fusewp_queue_job_failed', [$this, 'job_failed']);

        add_action('admin_footer', [$this, 'js_script']);

        add_action('wp_ajax_fusewp_bulk_sync_status', [$this, 'bulk_sync_status_ajax_handler']);
    }

    public function get_pending_sync_jobs_count()
    {
        global $wpdb;

        $jobs_table = $wpdb->prefix . 'fusewp_queue_jobs';

        if ( ! self::has_rule_column()) {
            $count = $wpdb->get_var("SELECT COUNT(id) FROM {$jobs_table} WHERE job LIKE '%fwp_bulk_syncing%'");

            return absint($count);
        }

        $count = absint($wpdb->get_var("SELECT COUNT(id) FROM {$jobs_table} WHERE rule_id > 0"));

        // jobs queued before they carried their rule are only found by the text match, while any are left.
        if (get_option(self::LEGACY_JOBS)) {
            $legacy = absint($wpdb->get_var("SELECT COUNT(id) FROM {$jobs_table} WHERE rule_id = 0 AND job LIKE '%fwp_bulk_syncing%'"));

            if ($legacy) {
                $count += $legacy;
            } else {
                delete_option(self::LEGACY_JOBS);
            }
        }

        return $count;
    }

    /**
     * Whether the queue table has its (indexed) rule_id column, DB update 3; else jobs are matched by their "ru".
     */
    public static function has_rule_column()
    {
        if (is_null(self::$rule_column)) {
            global $wpdb;

            self::$rule_column = (bool)$wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}fusewp_queue_jobs LIKE 'rule_id'");
        }

        return self::$rule_column;
    }

    /**
     * Forget the column check, so the next one sees a column added by a database update in this request.
     */
    public static function reset_rule_column()
    {
        self::$rule_column = null;
    }

    /**
     * SQL matching a rule's queued jobs (each job carries its rule as "ru", also in rule_id once there).
     */
    protected static function rule_jobs_where($rule_id)
    {
        global $wpdb;

        if (self::has_rule_column()) return $wpdb->prepare('rule_id = %d', absint($rule_id));

        return $wpdb->prepare('job LIKE %s', '%' . $wpdb->esc_like('s:2:"ru";i:' . absint($rule_id) . ';') . '%');
    }

    /**
     * A rule's bulk-sync records still queued.
     */
    public static function pending_for_rule($rule_id)
    {
        global $wpdb;

        return absint($wpdb->get_var("SELECT COUNT(id) FROM {$wpdb->prefix}fusewp_queue_jobs WHERE " . self::rule_jobs_where($rule_id)));
    }

    /**
     * A rule's records still queued while its bulk sync hasn't finished; found none
     * (and it isn't queueing), it is recorded finished, so the queue isn't read again.
     *
     * @return int
     */
    public static function pending($rule_id)
    {
        $state = self::rule_state($rule_id);

        if ( ! $state || $state['finished']) return 0;

        $pending = self::pending_for_rule($rule_id);

        if ( ! $pending && ! self::is_queueing($rule_id)) {
            self::save_rule_state($rule_id, array_merge($state, ['finished' => time()]));
        }

        return $pending;
    }

    /**
     * @return array|null started, total, finished (0 while running), or null when never bulk synced.
     */
    public static function rule_state($rule_id)
    {
        $state = get_option(self::RULES . absint($rule_id));

        return is_array($state) ? $state : null;
    }

    protected static function save_rule_state($rule_id, $state)
    {
        update_option(self::RULES . absint($rule_id), $state, false);
    }

    /**
     * Records queued so far by a run still queueing, or by one whose request died while queueing (null once a run
     * queued all its records). An option of its own: written page by page, so never over the state a Cancel or
     * the last job writes meanwhile.
     */
    public static function queued_so_far($rule_id)
    {
        $queued = get_option(self::RULES . absint($rule_id) . '_queued', null);

        return is_null($queued) ? null : (int)$queued;
    }

    /**
     * Whether a rule's bulk sync still has records queued (only looked up while it hasn't finished).
     */
    public static function is_running($rule_id)
    {
        return self::is_queueing($rule_id) || self::pending($rule_id) > 0;
    }

    /**
     * Whether a bulk sync of the rule is still queueing its records (a lock older than an hour is from a
     * request that died).
     */
    public static function is_queueing($rule_id)
    {
        global $wpdb;

        // from the table, not the options cache: another request may have taken it since.
        return (int)$wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::RULES . absint($rule_id) . '_queueing')) > time() - HOUR_IN_SECONDS;
    }

    /**
     * Whether any rule's bulk sync is still queueing its records (a lock younger than an hour).
     */
    protected static function any_queueing()
    {
        global $wpdb;

        return (bool)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) > %d",
            $wpdb->esc_like(self::RULES) . '%' . $wpdb->esc_like('_queueing'),
            time() - HOUR_IN_SECONDS
        ));
    }

    /**
     * Take the rule's queueing lock: one request only (INSERT IGNORE), or one left by a request that died
     * an hour+ ago.
     *
     * @return bool
     */
    protected static function lock($rule_id)
    {
        global $wpdb;

        $name = self::RULES . absint($rule_id) . '_queueing';

        $taken = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, time()))
                 || $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d", time(), $name, time() - HOUR_IN_SECONDS));

        wp_cache_delete($name, 'options');
        wp_cache_delete('notoptions', 'options');

        return (bool)$taken;
    }

    /**
     * Why a rule can't be bulk synced now: its last bulk sync is still running.
     *
     * @return string "" when it can.
     */
    protected function refusal($sync_rule)
    {
        return self::is_running($sync_rule->id) ? esc_html__('This rule is already being bulk-synced. Wait for it to finish.', 'fusewp') : '';
    }

    public function queue_admin_notices()
    {
        $this->complete_if_held();

        $notices = [];

        // a bulk sync that didn't start, for the admin who asked.
        $refused = get_transient('fusewp_bulk_sync_refused_' . get_current_user_id());

        if ($refused) {
            delete_transient('fusewp_bulk_sync_refused_' . get_current_user_id());

            /* translators: %s: why */
            printf('<div class="notice notice-error"><p>%s</p></div>', sprintf(esc_html__('Bulk sync didn\'t start. %s', 'fusewp'), esc_html($refused)));
        }

        if (fusewp_is_bulk_sync_flag_exists('fwp_bsp_completed')) {

            $notices[] = [
                'id'      => 'fwp_bsp_completed',
                'message' => esc_html__('The bulk-sync operation has been successfully completed.', 'fusewp'),
                'type'    => 'success',
                'expiry'  => 'forever'
            ];
        }

        if ( ! fusewp_is_bulk_sync_flag_exists('fwp_bsp_completed')) {
            // only do the below if sync completed flag is not set
            $pending_jobs_count = $this->get_pending_sync_jobs_count();

            if ($pending_jobs_count > 0) {

                $notices[] = [
                    'id'      => 'fwp_bsp_pending_jobs',
                    'message' => sprintf(
                        esc_html__('Bulk-sync in progress: %s records left to be processed. You will be notified upon completion.', 'fusewp'),
                        '<strong>' . $pending_jobs_count . '</strong>'
                    ),
                    'type'    => 'info',
                    'expiry'  => 'forever'
                ];
            }
        }

        foreach ($notices as $notice) {
            $notice_type = ! empty($notice['type']) ? $notice['type'] : 'info';
            $notice_id   = '';

            if (isset($notice['expiry'])) {
                $notice_id = sprintf('fwp_bulk_sync_notice_%s-%s', $notice['id'], $notice['expiry']);
                if ( ! PAnD::is_admin_notice_active($notice_id)) continue;
            }

            echo '<div data-dismissible="' . esc_attr($notice_id) . '" class="notice notice-' . $notice_type . ' is-dismissible">';
            echo "<p>" . $notice['message'] . "</p>";
            echo '</div>';
        }
    }

    /**
     * Cancel a rule's running bulk sync: its queued records are removed, the others' kept.
     */
    public function handle_cancel_bulk_sync_action()
    {
        if (fusewpVarGET('fusewp_sync_action') == 'cancel_bulk_sync' && isset($_GET['id']) && current_user_can('manage_options')) {

            check_admin_referer('fusewp_sync_rule_cancel_bulk_sync');

            global $wpdb;

            $rule_id = absint($_GET['id']);

            $wpdb->query("DELETE FROM {$wpdb->prefix}fusewp_queue_jobs WHERE " . self::rule_jobs_where($rule_id));

            $state = self::rule_state($rule_id);

            if ($state && ! $state['finished']) {
                self::save_rule_state($rule_id, array_merge($state, ['finished' => time(), 'cancelled' => true]));
            }

            // a run still queueing sees the cancel and stops; its lock goes with it.
            delete_option(self::RULES . $rule_id . '_queueing');
            delete_option(self::RULES . $rule_id . '_queued');

            // nothing left to process: no rule is running any longer. Not "completed": the running notice goes
            // by itself, as nothing is pending.
            if (0 === $this->get_pending_sync_jobs_count()) {
                self::finish_all_running();
            }

            wp_safe_redirect(FUSEWP_SYNC_SETTINGS_PAGE);
            exit;
        }
    }

    public function handle_bulk_sync_action()
    {
        if (fusewpVarGET('fusewp_sync_action') == 'bulk_sync' && isset($_GET['id']) && current_user_can('manage_options')) {

            check_admin_referer('fusewp_sync_rule_bulk_sync');

            fusewp_set_time_limit();

            $sync_rule = fusewp_sync_get_rule(absint($_GET['id']));

            $refused = $sync_rule ? $this->refusal($sync_rule) : esc_html__('The sync rule wasn\'t found.', 'fusewp');

            if ('' !== $refused) {
                set_transient('fusewp_bulk_sync_refused_' . get_current_user_id(), $refused, 5 * MINUTE_IN_SECONDS);
                wp_safe_redirect(FUSEWP_SYNC_SETTINGS_PAGE);
                exit;
            }

            // taken before queueing (which can take minutes), so a second click is refused meanwhile.
            if ( ! self::lock($sync_rule->id)) {
                set_transient('fusewp_bulk_sync_refused_' . get_current_user_id(), esc_html__('This rule is already being bulk-synced. Wait for it to finish.', 'fusewp'), 5 * MINUTE_IN_SECONDS);
                wp_safe_redirect(FUSEWP_SYNC_SETTINGS_PAGE);
                exit;
            }

            // running from now: the last record's job marks it finished.
            $started = time();
            self::save_rule_state($sync_rule->id, ['started' => $started, 'total' => 0, 'finished' => 0]);
            update_option(self::RULES . absint($sync_rule->id) . '_queued', 0, false);

            // this run was cancelled (Cancel Bulk Sync). Only this run: after a cancel, a new click may
            // have started another.
            $cancelled = function () use ($sync_rule, $started) {
                wp_cache_delete(self::RULES . absint($sync_rule->id), 'options');
                $state = (array)self::rule_state($sync_rule->id);

                return ! empty($state['cancelled']) || (int)fusewpVar($state, 'started') !== $started;
            };

            fusewp_delete_bulk_sync_flag('fwp_bsp_completed');
            fusewp_delete_bulk_sync_flag('fwp_bsp_pending_jobs');

            $total = 0;

            $source_id = fusewp_sync_get_real_source_id($sync_rule->source);

            $sync_rule_source_obj = fusewp_get_registered_sync_sources($source_id);

            $source_item_id = fusewp_sync_get_source_item_id($sync_rule->source);

            $page   = 1;
            $number = apply_filters('fusewp_bulk_sync_data_limit', 1000, $source_id, $source_item_id);
            $loop   = true;

            while ($loop === true) {

                if ($cancelled()) break;

                $records = $sync_rule_source_obj->get_bulk_sync_data($source_item_id, $page, $number);

                if ( ! empty($records) && is_array($records)) {

                    $record_count = count($records);

                    foreach ($records as $index => $record) {

                        QueueManager::push([
                            'action' => 'fwp_bulk_syncing',
                            // using single/double letter as array key to reduce the batch/process item payload
                            's'      => $source_id,
                            'si'     => $source_item_id,
                            'i'      => $index,
                            'r'      => $record,
                            'ru'     => absint($sync_rule->id),
                            // its place in the rule's bulk sync: the last one checks whether it's over.
                            'n'      => ++$total,
                        ]);
                    }

                    if ($record_count < $number || $record_count > $number) $loop = false;

                    $page++;

                    // the count so far: should this request die, the rule shows what was queued. And the lock renewed:
                    // a run queueing for over an hour isn't taken for one that died (finished early, or its lock taken
                    // by a new click). Neither after a Cancel, which removed them (a new click may be using them).
                    if ( ! $cancelled()) {
                        update_option(self::RULES . absint($sync_rule->id) . '_queued', $total, false);

                        global $wpdb;
                        $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", time(), self::RULES . absint($sync_rule->id) . '_queueing'));
                        wp_cache_delete(self::RULES . absint($sync_rule->id) . '_queueing', 'options');
                    }

                } else {
                    $loop = false;
                }
            }

            // cancelled while queueing: the records queued after the cancel go too, and the lock and
            // the rule's state are left to the cancel (and to any run started since).
            if ($cancelled()) {
                global $wpdb;
                if ( ! empty(fusewpVar((array)self::rule_state($sync_rule->id), 'cancelled'))) {
                    $wpdb->query("DELETE FROM {$wpdb->prefix}fusewp_queue_jobs WHERE " . self::rule_jobs_where($sync_rule->id));
                }

                wp_safe_redirect(FUSEWP_SYNC_SETTINGS_PAGE);
                exit;
            }

            // every record queued: not a run that stopped early (gone before the lock, so a finished run never has it).
            delete_option(self::RULES . absint($sync_rule->id) . '_queued');
            delete_option(self::RULES . absint($sync_rule->id) . '_queueing');

            // the queue may have worked through every record while this was queueing (checked
            // after the lock is gone, so a last job finishing meanwhile isn't missed).
            $state = (array)self::rule_state($sync_rule->id);
            $done  = ! $total || ! self::pending_for_rule($sync_rule->id);

            self::save_rule_state($sync_rule->id, array_merge($state, ['total' => $total, 'finished' => $done ? (fusewpVar($state, 'finished') ?: time()) : 0]));


            // nothing left in the queue (it got through while this was queueing, which held the notice back): complete.
            if ( ! $this->get_pending_sync_jobs_count()) $this->complete();

            wp_safe_redirect(FUSEWP_SYNC_SETTINGS_PAGE);
            exit;
        }
    }

    public function handler($item)
    {
        if (isset($item['action']) && $item['action'] == 'fwp_bulk_syncing') {

            if ( ! defined('FUSEWP_BULK_SYNC_PROCESS_TASK')) {
                define('FUSEWP_BULK_SYNC_PROCESS_TASK', 'true');
            }

            fusewp_get_registered_sync_sources($item['s'])->bulk_sync_handler($item);

            // only once the record is done: a failed one is retried and still counts as pending. If it fails for
            // good, the rule shows finished once it's gone from the queue (pending()).
            self::maybe_finish($item);

            $throttle_seconds = max(0, apply_filters('fusewp_bulk_rate_throttle_seconds', 0, $item));

            // Let the server breathe a little.
            sleep($throttle_seconds);

            if ($this->get_pending_sync_jobs_count() <= 1) $this->complete();
        }
    }

    /**
     * The queue's bulk records are done: the completed notice, and every rule still running marked finished. Not while
     * another rule's bulk sync is still queueing its records (it would read completed early): held instead, and
     * completed by complete_if_held() once nothing is queued or queueing (the queueing ended, was cancelled or died).
     */
    protected function complete()
    {
        if (self::any_queueing()) {
            update_option(self::COMPLETION_HELD, 1, false);

            return;
        }

        delete_option(self::COMPLETION_HELD);

        fusewp_set_bulk_sync_flag('fwp_bsp_completed');

        self::finish_all_running();
    }

    protected function complete_if_held()
    {
        if (get_option(self::COMPLETION_HELD) && ! $this->get_pending_sync_jobs_count()) $this->complete();
    }

    /**
     * A bulk sync record that failed for good is gone from the queue without reaching the end of handler(): when it
     * was the last one, the bulk sync is completed here instead, or its notice would never show.
     *
     * @param object $job
     */
    public function job_failed($job)
    {
        if ('fwp_bulk_syncing' !== ($job->job_args['action'] ?? '') || $this->get_pending_sync_jobs_count() > 0) return;

        $this->complete();
    }

    /**
     * Record the rule's bulk sync finished once its own records are done (this one is
     * still queued while it runs). The queue is read only for the rule's last record
     * (or a job queued without its place), not once a record, and never again once
     * it's finished; nor while it's still queueing, as more records are on their way.
     *
     * @param array $item
     */
    protected static function maybe_finish($item)
    {
        $rule_id = absint(fusewpVar($item, 'ru', 0));
        $state   = $rule_id ? self::rule_state($rule_id) : null;

        if ( ! $state || $state['finished'] || ! $state['total']) return;

        $n = absint(fusewpVar($item, 'n', 0));

        if ($n && $n < $state['total']) return;

        if (self::pending_for_rule($rule_id) <= 1 && ! self::is_queueing($rule_id)) {
            self::save_rule_state($rule_id, array_merge($state, ['finished' => time()]));
        }
    }

    /**
     * The whole queue is done: every rule still marked running is finished, even when its last record
     * wasn't seen near the end of a queue longer than 100 jobs.
     */
    protected static function finish_all_running()
    {
        global $wpdb;

        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like(self::RULES) . '%'));

        foreach ($names as $name) {
            $state = get_option($name);

            // a rule still queueing has more records on their way.
            if (is_array($state) && ! $state['finished'] && ! self::is_queueing((int)substr($name, strlen(self::RULES)))) {
                update_option($name, array_merge($state, ['finished' => time()]), false);
            }
        }
    }

    public function bulk_sync_status_ajax_handler()
    {
        check_ajax_referer('fusewp_bulk_sync_status', 'csrf');

        if (current_user_can('manage_options')) {
            wp_send_json_success($this->get_pending_sync_jobs_count());
        }
    }

    public function js_script()
    {
        ?>
        <script>
            (function ($) {
                var interval_seconds = '<?php echo apply_filters('fusewp_fusewp_bulk_sync_status_interval_seconds', 5000) ?>';
                setTimeout(function () {
                    if ($('[data-dismissible="fwp_bulk_sync_notice_fwp_bsp_pending_jobs-forever"]').length > 0) {
                        setInterval(function () {
                            $.post(ajaxurl, {
                                    csrf: '<?php echo wp_create_nonce('fusewp_bulk_sync_status') ?>',
                                    action: "fusewp_bulk_sync_status",
                                }, function (response) {
                                    $('[data-dismissible="fwp_bulk_sync_notice_fwp_bsp_pending_jobs-forever"] p strong').text(response.data);

                                    if (response.data <= 0) {
                                        window.location.reload();
                                    }
                                }
                            );
                        }, interval_seconds);
                    }
                }, interval_seconds)
            })(jQuery);
        </script>
        <?php
    }

    /**
     * @return self
     */
    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}