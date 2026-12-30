<?php

//if uninstall not called from WordPress exit
use FuseWP\Core\Core;

if ( ! defined('WP_UNINSTALL_PLUGIN')) {
    exit();
}

// Lite and Premium are separate plugins (fusewp/ and fusewp-pro/) sharing the same tables and settings. When
// one is deleted while the other is still installed, eg. Lite after upgrading to Premium, nothing is removed.
// WordPress loads only the plugin being deleted here, so the installed plugins are checked, not the active ones.
foreach (get_plugins() as $file => $plugin) {
    if ($file !== WP_UNINSTALL_PLUGIN && 'fusewp' === ($plugin['TextDomain'] ?? '')) return;
}

if (function_exists('fusewp_get_settings')) return;

include_once(dirname(__FILE__) . '/fusewp.php');

/**
 * Remove this site's FuseWP data, when its "Remove Data on Uninstall" is ticked.
 */
function fusewp_mo_uninstall_function()
{
    global $wpdb;

    // its scheduled tasks always go: without the plugin they do nothing. The second is the sync queue's.
    foreach (['fusewp_daily_recurring_job', 'fusewp_core_queuemanager_connection'] as $hook) {
        wp_unschedule_hook($hook);
    }

    // read for each site (fusewp_get_settings() keeps the first site's).
    $settings = get_option(FUSEWP_SETTINGS_DB_OPTION_NAME, []);

    if ('yes' !== ($settings['remove_plugin_data'] ?? '')) return;

    // its tables: sync rules, sync log, queue and opt-in consents.
    foreach ([Core::sync_rule_db_table(), Core::sync_log_db_table(), Core::queue_db_table(), Core::optin_consent_db_table()] as $table) {
        $wpdb->query("DROP TABLE IF EXISTS $table");
    }

    // its options and transients (settings, licence, OAuth tokens, bulk sync progress). Named first, so each
    // one's cached copy goes too: an option that isn't autoloaded is cached under its own name.
    $where = "option_name LIKE 'fusewp\_%' OR option_name LIKE '\_transient\_fusewp\_%'
         OR option_name LIKE '\_transient\_timeout\_fusewp\_%' OR option_name LIKE '\_site\_transient\_fusewp\_%'
         OR option_name LIKE '\_site\_transient\_timeout\_fusewp\_%'";

    $options = $wpdb->get_col("SELECT option_name FROM $wpdb->options WHERE $where");

    $wpdb->query("DELETE FROM $wpdb->options WHERE $where");

    foreach ((array)$options as $name) wp_cache_delete($name, 'options');

    delete_site_option('pand-' . md5('fusewp-review-plugin-notice'));

    // the opt-in tick on orders, donations and bookings.
    $meta = "meta_key LIKE 'fusewp\_%' OR meta_key LIKE '\_fusewp\_%'";

    $post_meta_deleted = (int)$wpdb->query("DELETE FROM $wpdb->postmeta WHERE $meta");

    foreach (['wc_orders_meta', 'edd_ordermeta', 'give_donationmeta'] as $table) {

        $table = $wpdb->prefix . $table;

        if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table)) === $table) {
            $wpdb->query("DELETE FROM $table WHERE $meta");
        }
    }

    // the deletes above bypass the options and meta APIs: drop their cached copies. Not wp_cache_flush(), which
    // on a network with a persistent object cache would empty the shared cache once per site. Transients kept
    // only in a persistent object cache (not in the options table) can't be listed; they expire.
    wp_cache_delete('alloptions', 'options');
    wp_cache_delete('notoptions', 'options');

    // only when rows went: on a big network each flush can be a full scan of the cache.
    if ($post_meta_deleted > 0 && function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
        wp_cache_flush_group('post_meta');
    }
}

if ( ! is_multisite()) {
    fusewp_mo_uninstall_function();
} else {

    // every site, 100 at a time.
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
