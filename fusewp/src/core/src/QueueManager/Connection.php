<?php

namespace FuseWP\Core\QueueManager;

use FuseWPVendor\WP_Queue\Connections\DatabaseConnection;
use FuseWPVendor\WP_Queue\Exceptions\WorkerAttemptsExceededException;
use FuseWPVendor\WP_Queue\Job;

class Connection extends DatabaseConnection
{
    public function __construct($wpdb)
    {
        parent::__construct($wpdb);

        $this->jobs_table = $wpdb->prefix . 'fusewp_queue_jobs';
    }

    /**
     * If an unsubscribe sync job of a user has another job to resubscribe them again in queue,
     * remove the unsubscribe job from queue.
     *
     * @return void
     */
    protected function remove_unsubscribe_sync_jobs_with_resubscribe_action()
    {
        if (!apply_filters('fusewp_remove_unsubscribe_sync_jobs_with_resubscribe_action', true)) return;

        if (defined('FUSEWP_BULK_SYNC_PROCESS_TASK')) return;

        // limit to 10 (now extended to 100) so we don't have to deal with large queue data - just in case.
        $sql = "SELECT id, job FROM {$this->jobs_table} WHERE job LIKE '%subscribe_user%' ORDER BY available_at ASC, id ASC LIMIT 100";

        $result = $this->database->get_results($sql);

        $subscribe_bucket = [];
        $unsubscribe_bucket = [];

        $unsubscribe_jobs_to_remove = [];

        foreach ($result as $item) {
            $job = unserialize($item->job);
            if (isset($job->job_args["action"]) && "subscribe_user" == $job->job_args["action"]) {
                $subscribe_bucket[$item->id] = $job->job_args;
            }

            if (isset($job->job_args["action"]) && "unsubscribe_user" == $job->job_args["action"]) {
                $unsubscribe_bucket[$item->id] = $job->job_args;
            }
        }

        foreach ($unsubscribe_bucket as $db_id => $item) {
            $source_id     = $item['source_id'] ?? '';
            $list_id       = $item['list_id'] ?? '';
            $email_address = $item['email_address'] ?? '';
            $integration   = $item['integration'] ?? '';

            foreach ($subscribe_bucket as $_db_id => $_item) {

                $_source_id     = $_item['source_id'] ?? '';
                $_list_id       = $_item['list_id'] ?? '';
                $_email_address = $_item['email_address'] ?? '';
                $_integration   = $_item['integration'] ?? '';

                if (
                    $_source_id == $source_id &&
                    $_list_id == $list_id &&
                    $_email_address == $email_address &&
                    $_integration == $integration
                ) {

                    $unsubscribe_jobs_to_remove[] = $db_id;
                }
            }
        }

        if ( ! empty($unsubscribe_jobs_to_remove)) {
            $this->database->query(
                $this->database->prepare(
                    "DELETE FROM {$this->jobs_table} WHERE id IN (" . implode(',', array_fill(0, count($unsubscribe_jobs_to_remove), '%d')) . ")",
                    $unsubscribe_jobs_to_remove
                )
            );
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
        $sql = $this->database->prepare("SELECT * FROM {$this->jobs_table} WHERE reserved_at IS NULL AND attempts <= 5 AND available_at <= %s ORDER BY priority, available_at, id LIMIT 1", $this->datetime());
        $raw_job = $this->database->get_row($sql);
        if (is_null($raw_job)) {
            return false;
        }

        $job = $this->vitalize_job($raw_job);

        if ($job && $job->attempts() > 5) {
            $this->failure($job, new WorkerAttemptsExceededException());

            return false;
        }

        if ($job && is_a($job, Job::class)) {
            $this->reserve($job);
        }

        return $job;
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

        return true;
    }

    public function failed_jobs()
    {
        return [];
    }
}