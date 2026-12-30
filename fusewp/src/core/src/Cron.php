<?php

namespace FuseWP\Core;


class Cron
{
    public function __construct()
    {
        add_action('init', [$this, 'create_recurring_schedule']);

        add_action('fusewp_daily_recurring_job', [$this, 'clear_stale_bulk_sync_processed_records']);
    }

    public function create_recurring_schedule()
    {
        if ( ! wp_next_scheduled('fusewp_daily_recurring_job')) {
            wp_schedule_event(time(), 'daily', 'fusewp_daily_recurring_job');
        }
    }

    /**
     * The processed records are transients that expire; the option that held them before goes.
     */
    public function clear_stale_bulk_sync_processed_records()
    {
        delete_option('fusewp_bulk_sync_processed_cache');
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