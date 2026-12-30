<?php

namespace FuseWP\Core\QueueManager;

use FuseWPVendor\WP_Queue\Connections\DatabaseConnection;
use FuseWPVendor\WP_Queue\Exceptions\WorkerAttemptsExceededException;
use FuseWPVendor\WP_Queue\Job;
use FuseWP\Core\Sync\Sources\SyncQueueHandler;

class Connection extends DatabaseConnection
{
    public function __construct($wpdb)
    {
        parent::__construct($wpdb);

        $this->jobs_table = $wpdb->prefix . 'fusewp_queue_jobs';
    }

    /**
     * An email changed again before its first change's job ran (a → b, then b → c). Run apart, a first job that failed
     * and waits for its retry runs after the second, which finds no contact under b and adds c; the retry then renames
     * a to b: two contacts. Per source, rule, list and integration:
     * - the earlier rename already done in the integration (another list's job for that change): it's dropped, and the
     *   later job renames on from b as queued;
     * - otherwise the later job renames from the first address (a → c), keeping b in `email_change_via`, and the
     *   earlier job goes. Where the integration can look contacts up and the contact is already at b (the earlier
     *   job renamed, then failed on a later step), it renames from b (SyncQueueHandler::rename_target_is_free()).
     * A change back (a → b → a) leaves an ordinary subscribe for a. A job another worker took meanwhile is left alone.
     *
     * @param object[] $result queued jobs (id, job), none running
     *
     * @return object[] what's left of them
     */
    protected function merge_chained_email_changes($result)
    {
        $by_id = [];
        foreach ($result as $item) $by_id[(int)$item->id] = $item;
        ksort($by_id);

        $renames = $removed = [];

        foreach ($by_id as $id => $item) {

            $job  = unserialize($item->job);
            $args = $job->job_args ?? [];

            if ('subscribe_user' !== ($args['action'] ?? '') || '' === SyncQueueHandler::old_email_to_send($args)) continue;

            $chain   = implode('|', [$args['source_id'] ?? '', $args['rule_id'] ?? '', $args['list_id'] ?? '', $args['integration'] ?? '']);
            $earlier = $renames[$chain][strtolower($args['old_email_address'])] ?? null;

            if ($earlier && SyncQueueHandler::email_change_done($earlier['args'])) {

                if ($this->delete_unreserved($earlier['id'])) $removed[] = $earlier['id'];

            } elseif ($earlier) {

                $merged                                = clone $job;
                $merged->job_args['old_email_address'] = $earlier['args']['old_email_address'];
                $merged->job_args['email_change_via']  = array_merge($earlier['args']['email_change_via'] ?? [], [$args['old_email_address']]);

                // the later job first, then the earlier one gone: undone if that one was taken meanwhile.
                if ($this->update_unreserved($id, $merged)) {
                    if ($this->delete_unreserved($earlier['id'])) {
                        $removed[] = $earlier['id'];
                        $job       = $merged;
                        $item->job = serialize($merged);
                    } else {
                        $this->update_unreserved($id, $job);
                    }
                }
            }

            $renames[$chain][strtolower($job->job_args['email_address'])] = ['id' => $id, 'args' => $job->job_args];
        }

        return array_values(array_diff_key($by_id, array_flip($removed)));
    }

    protected function update_unreserved($id, $job)
    {
        return (bool)$this->database->query($this->database->prepare(
            "UPDATE {$this->jobs_table} SET job = %s WHERE id = %d AND reserved_at IS NULL", serialize($job), $id
        ));
    }

    protected function delete_unreserved($id)
    {
        return (bool)$this->database->query($this->database->prepare(
            "DELETE FROM {$this->jobs_table} WHERE id = %d AND reserved_at IS NULL", $id
        ));
    }

    /**
     * Where a user has both a subscribe and an unsubscribe job queued for the same list, keep only the newest.
     *
     * @return void
     */
    protected function remove_unsubscribe_sync_jobs_with_resubscribe_action()
    {
        if (!apply_filters('fusewp_remove_unsubscribe_sync_jobs_with_resubscribe_action', true)) return;

        if (defined('FUSEWP_BULK_SYNC_PROCESS_TASK')) return;

        // only jobs due within the default delay plus an hour (a retry's wait): a resubscribe that
        // cancels an unsubscribe due now was queued around the same time, and the bound keeps this
        // LIKE off jobs scheduled far ahead. Jobs already running are left alone. Limit to 100 for large queues - just in case.
        // Email changes come first, so a change waiting for its retry is still merged with a later one
        // (merge_chained_email_changes()) when a bulk sync has queued hundreds of jobs ahead of it.
        $window = max(0, (int)apply_filters('fusewp_queue_manager_default_delay_seconds', 0)) + HOUR_IN_SECONDS;

        $sql = $this->database->prepare(
            "SELECT id, job FROM {$this->jobs_table} WHERE reserved_at IS NULL AND available_at <= %s AND job LIKE %s
             ORDER BY (job LIKE %s AND job NOT LIKE %s) DESC, available_at ASC, id ASC LIMIT 100",
            $this->datetime($window),
            '%' . $this->database->esc_like('subscribe_user') . '%',
            '%' . $this->database->esc_like('"old_email_address";s:') . '%',
            '%' . $this->database->esc_like('"old_email_address";s:0:') . '%'
        );

        $result = $this->merge_chained_email_changes((array)$this->database->get_results($sql));

        // per source, rule, list, email and integration, only the newest of the queued subscribe / unsubscribe jobs counts:
        // a newer subscribe cancels an older unsubscribe (eg. a Woo subscription going on-hold and straight back to
        // active), and a newer unsubscribe cancels an older subscribe (eg. an order created pending and paid a moment
        // later: the buyer mustn't stay on the "Pending payment" list). Jobs run unsubscribes first, so without this
        // the older subscribe would win. The rule is part of the key: one product's rule mustn't cancel another's.
        // A subscribe that also changes the email is kept, so the change isn't lost (and as a subscribe it then
        // cancels other rules' unsubscribes for that list and email, below), unless a newer unsubscribe of its own
        // rule follows it (eg. the email changed, then the user was deleted): then the unsubscribe wins, and goes to
        // the old address, which the contact still has. Unsubscribes run first, so keeping both would leave the
        // renamed contact subscribed.
        $newest  = [];
        $jobs    = [];
        $objects = [];
        $removal = [];

        foreach ($result as $item) {

            $job    = unserialize($item->job);
            $args   = $job->job_args ?? [];
            $action = $args['action'] ?? '';

            if ( ! in_array($action, ['subscribe_user', 'unsubscribe_user'], true)) continue;

            $key = implode('|', [$args['source_id'] ?? '', $args['rule_id'] ?? '', $args['list_id'] ?? '', $args['email_address'] ?? '', $args['integration'] ?? '']);

            $jobs[$key][(int)$item->id] = $args;
            $objects[(int)$item->id]    = $job;
            $newest[$key]               = max($newest[$key] ?? 0, (int)$item->id);
        }

        $kept      = [];
        $rewritten = [];
        $rewrites  = [];

        foreach ($jobs as $key => $group) {

            ksort($group);

            $latest_action = $group[$newest[$key]]['action'];

            // a rename still to happen (not done by an earlier job).
            $is_rename = fn($args) => 'subscribe_user' === $args['action'] && '' !== SyncQueueHandler::old_email_to_send($args);

            if ('unsubscribe_user' === $latest_action) {

                $old_email = '';

                foreach ($group as $db_id => $args) {
                    if ($is_rename($args)) $old_email = (string)$args['old_email_address'];
                }

                if ('' !== $old_email) {
                    $objects[$newest[$key]]->job_args['email_address'] = $old_email;
                    $group[$newest[$key]]['email_address']             = $old_email;

                    // saved once the jobs it replaces are gone (below).
                    $rewrites[$newest[$key]] = array_keys(array_filter($group, $is_rename));

                    // it stands for this rule's newest change: another rule's older subscribe doesn't cancel it.
                    $rewritten[$newest[$key]] = true;
                }
            }

            foreach ($group as $db_id => $args) {

                if ($db_id !== $newest[$key] && $args['action'] !== $latest_action && ($latest_action === 'unsubscribe_user' || ! $is_rename($args))) {
                    $removal[] = $db_id;
                    continue;
                }

                // what's left, per source, list, email and integration across rules (see below).
                $kept[implode('|', [$args['source_id'] ?? '', $args['list_id'] ?? '', $args['email_address'] ?? '', $args['integration'] ?? ''])][$db_id] = $args['action'];
            }
        }

        // across rules of one source, a subscribe wins: eg. the "Any" rule still subscribes someone a product rule
        // unsubscribes from the same list. Unsubscribing first and subscribing again would drop them, or with double
        // opt-in leave them waiting to confirm.
        foreach ($kept as $actions) {
            if ( ! in_array('subscribe_user', $actions, true)) continue;

            foreach ($actions as $db_id => $action) {
                if ('unsubscribe_user' === $action && ! isset($rewritten[$db_id])) $removal[] = $db_id;
            }
        }

        // the renames an unsubscribe stands in for go with its rewrite (below), not here.
        $removal = array_diff($removal, ...array_values($rewrites ?: [[]]));

        if ( ! empty($removal)) {
            $this->database->query(
                $this->database->prepare(
                    "DELETE FROM {$this->jobs_table} WHERE reserved_at IS NULL AND id IN (" . implode(',', array_fill(0, count($removal), '%d')) . ")",
                    $removal
                )
            );
        }

        // an unsubscribe moved to the old address, and the renames it stands in for removed, only with all of them held:
        // claimed one by one (another worker may take any of them meanwhile), so it's known which are this request's to
        // let go. One taken elsewhere: the rest are let go and all run as queued.
        foreach ($rewrites as $id => $replaced) {

            $held = [];

            foreach (array_merge($replaced, [$id]) as $job_id) {
                if ( ! $this->database->query($this->database->prepare("UPDATE {$this->jobs_table} SET reserved_at = %s WHERE id = %d AND reserved_at IS NULL", $this->datetime(), $job_id))) break;
                $held[] = $job_id;
            }

            if (count($held) === count($replaced) + 1) {
                $this->database->query($this->database->prepare(
                    "DELETE FROM {$this->jobs_table} WHERE id IN (" . implode(',', array_fill(0, count($replaced), '%d')) . ")", $replaced
                ));
                $this->database->query($this->database->prepare(
                    "UPDATE {$this->jobs_table} SET job = %s, reserved_at = NULL WHERE id = %d", serialize($objects[$id]), $id
                ));
                continue;
            }

            foreach ($held as $job_id) {
                $this->database->query($this->database->prepare("UPDATE {$this->jobs_table} SET reserved_at = NULL WHERE id = %d", $job_id));
            }
        }
    }

    public function push(Job $job, $delay = 0, $priority = 0)
    {
        // this filter is particularly important if for example you syncing woo subscription to your CRM and you have a rule that add a user
        // whose sub is on-hold to a specific list and remove the user from the Active List. Because WooSub plugin typically changes the user status
        // to on-hold status before renewal and back to Active status after renewal, using this filter afford fusewp enough time to record the unsubscription and resubscription
        // and delay processing the jobs because of the status change so it can call remove_unsubscribe_sync_jobs_with_resubscribe_action() to prevent the unsubscription/resubscription in the connected CRM.
        // Update: it does not work in some sites. An alternative solution is setting "fusewp_remove_unsubscribe_sync_jobs_with_resubscribe_action" filter to FALSE
        $delay += (int)apply_filters('fusewp_queue_manager_default_delay_seconds', 0);

        $data = [
            'job' => serialize($job),
            'priority' => $priority,
            'available_at' => $this->datetime($delay),
            'created_at' => $this->datetime()
        ];

        // a bulk-sync job's rule, indexed (DB update 3) to count or cancel a rule's jobs.
        $rule_id = absint($job->job_args['ru'] ?? 0);

        if ($rule_id && \FuseWP\Core\Admin\BulkSyncHandler::has_rule_column()) $data['rule_id'] = $rule_id;

        $result = $this->database->insert($this->jobs_table, $data);

        if (!$result) {
            return false;
        }

        return $this->database->insert_id;
    }

    public function pop()
    {
        $this->remove_unsubscribe_sync_jobs_with_resubscribe_action();
        $this->release_reserved();

        // a job that keeps dying (a PHP error, a timeout) is never released with an exception: release_reserved() only
        // raises its attempts, until the query below never picks it again and it stays queued for good. Fail it.
        // Once a request: the lookup reads the whole table (nothing indexes it), so not before every job.
        static $swept = false;

        if ( ! $swept) {
            $swept = true;
            foreach ((array)$this->database->get_results("SELECT * FROM {$this->jobs_table} WHERE reserved_at IS NULL AND attempts > 5 LIMIT 10") as $raw_job) {
                // claimed first: another request sweeping too doesn't fail it twice.
                if ( ! $this->database->query($this->database->prepare("UPDATE {$this->jobs_table} SET reserved_at = %s WHERE id = %d AND reserved_at IS NULL", $this->datetime(), $raw_job->id))) continue;
                if ($job = $this->vitalize_job($raw_job)) $this->failure($job, new WorkerAttemptsExceededException());
            }
        }

        // the job is claimed only if it's still free: two queue runs at once (WP-Cron and a page load) may have read the
        // same job, and only one may run it. The other tries the next.
        for ($try = 0; $try < 3; $try++) {

            $sql     = $this->database->prepare("SELECT * FROM {$this->jobs_table} WHERE reserved_at IS NULL AND attempts <= 5 AND available_at <= %s ORDER BY priority, available_at, id LIMIT 1", $this->datetime());
            $raw_job = $this->database->get_row($sql);

            if (is_null($raw_job)) return false;

            if ( ! $this->database->query($this->database->prepare("UPDATE {$this->jobs_table} SET reserved_at = %s WHERE id = %d AND reserved_at IS NULL", $this->datetime(), $raw_job->id))) continue;

            return $this->vitalize_job($raw_job);
        }

        return false;
    }


    /**
     * {inheritDoc}
     *
     * Modified to add a small delay (1 minute) until the next attempt is made for a job
     *
     * @param Job $job
     *
     * @return bool
     */
    public function release(Job $job)
    {
        $data  = [
            'job'          => serialize($job),
            'attempts'     => $job->attempts(),
            'reserved_at'  => null,
            'available_at' => $this->datetime(HOUR_IN_SECONDS)
        ];
        $where = ['id' => $job->id()];
        if ($this->database->update($this->jobs_table, $data, $where)) {
            return \true;
        }

        return \false;
    }

    /**
     * Push a job onto the failure queue.
     *
     * @param Job $job
     * @param \Exception $exception
     *
     * @return bool
     */
    public function failure($job, \Exception $exception)
    {
        fusewp_log_error('-', 'failedJob| ' . $this->format_exception($exception) . ' | ' . serialize($job));

        $this->delete($job);

        /**
         * A job that failed for good (or reached its attempts limit), now removed from the queue.
         *
         * @param Job|object $job the job, or its raw row when it couldn't be read
         */
        do_action('fusewp_queue_job_failed', $job);

        return true;
    }

    public function failed_jobs()
    {
        return [];
    }
}