<?php

//if uninstall not called from WordPress exit
use FuseWP\Core\Core;

if ( ! defined('WP_UNINSTALL_PLUGIN')) {
    exit();
}

include_once(dirname(__FILE__) . '/fusewp.php');

function fusewp_mo_uninstall_function()
{
    $settings = get_option(FUSEWP_SETTINGS_DB_OPTION_NAME, []);

    if (is_array($settings) && ($settings['remove_plugin_data'] ?? '') === 'yes') {

        global $wpdb;

        $drop_tables = [];
        $drop_tables[] = "DROP TABLE IF EXISTS " . Core::sync_rule_db_table();
        $drop_tables[] = "DROP TABLE IF EXISTS " . Core::sync_log_db_table();
        $drop_tables[] = "DROP TABLE IF EXISTS " . Core::queue_db_table();
        $drop_tables[] = "DROP TABLE IF EXISTS " . Core::optin_consent_db_table();

        foreach ($drop_tables as $tables) {
            $wpdb->query($tables);
        }

        delete_option(FUSEWP_SETTINGS_DB_OPTION_NAME);
        delete_option('fusewp_install_date');

        delete_option('fusewp_bulk_sync_flag');
        delete_option('fusewp_dismiss_leave_review_forever');
        delete_option('fusewp_upgrader_success_flag');
        delete_option('fusewp_connect_token');
        delete_option('fusewp_bulk_sync_processed_cache');
        delete_option('fusewp_connection_health');

        // each sync rule's last bulk sync (BulkSyncHandler::RULES).
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('fusewp_bulk_sync_rule_') . '%'));

        delete_option('fusewp_license_status');
        delete_option('fusewp_license_expired_status');
        delete_option('fusewp_license_key');
        delete_option('fusewp_plugin_activated');
        delete_option('fusewp_db_ver');

        delete_site_option('pand-' . md5('fusewp-review-plugin-notice'));

    }
}

if ( ! is_multisite()) {
    fusewp_mo_uninstall_function();
} else {

    $offset = 0;

    do {
        $site_ids = get_sites(['fields' => 'ids', 'number' => 100, 'offset' => $offset]);

        foreach ($site_ids as $site_id) {
            $switched = switch_to_blog($site_id);

            try {
                fusewp_mo_uninstall_function();
            } finally {
                if ($switched) restore_current_blog();
            }
        }

        $offset += count($site_ids);
    } while (count($site_ids) === 100);
}