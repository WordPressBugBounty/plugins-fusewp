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

    /** set while bulk-sync jobs queued before they carried their rule (no "ru") may still be in the queue. */
    const LEGACY_JOBS = 'fusewp_queue_legacy_bulk_jobs';

    public function __construct()
    {
        add_action('admin_init', [$this, 'handle_bulk_sync_action']);
        add_action('admin_init', [$this, 'handle_cancel_bulk_sync_action']);

        add_action('fusewp_admin_notices', [$this, 'queue_admin_notices']);

        add_action('fusewp_queued_job_handler', [$this, 'handler']);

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
     * Whether a rule's bulk sync still has records queued (only looked up while it hasn't finished).
     */
    public static function is_running($rule_id)
    {
        $state = self::rule_state($rule_id);

        return $state && ! $state['finished'] && self::pending_for_rule($rule_id) > 0;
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
                        ]);
                    }

                    $total += $record_count;

                    if ($record_count < $number || $record_count > $number) $loop = false;

                    $page++;

                } else {
                    $loop = false;
                }
            }

            self::save_rule_state($sync_rule->id, ['started' => time(), 'total' => $total, 'finished' => $total ? 0 : time()]);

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

            $throttle_seconds = max(0, apply_filters('fusewp_bulk_rate_throttle_seconds', 0, $item));

            // Let the server breathe a little.
            sleep($throttle_seconds);

            $count = $this->get_pending_sync_jobs_count();

            if ($count <= 1) {
                fusewp_set_bulk_sync_flag('fwp_bsp_completed');

                self::finish_all_running();
            }

            // the rule's last record (this one is still queued while it runs): looked up only near the
            // end of the whole queue, so a big bulk sync isn't read through once a record.
            $rule_id = absint(fusewpVar($item, 'ru', 0));
            $state   = $rule_id && $count <= 100 ? self::rule_state($rule_id) : null;

            if ($state && ! $state['finished'] && ($count <= 1 || self::pending_for_rule($rule_id) <= 1)) {
                self::save_rule_state($rule_id, array_merge($state, ['finished' => time()]));
            }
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

            if (is_array($state) && ! $state['finished']) {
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