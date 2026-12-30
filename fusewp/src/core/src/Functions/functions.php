<?php

use FuseWP\Core\Core;
use FuseWP\Core\Integrations\AbstractIntegration;
use FuseWP\Core\Integrations\IntegrationInterface;
use FuseWP\Core\Sync\Sources\AbstractSyncSource;

function fusewp_get_settings($key)
{
    $data = fusewp_cache_transform('fusewp_settings_data', function () {
        return get_option(FUSEWP_SETTINGS_DB_OPTION_NAME, []);
    });

    return fusewpVar($data, $key);
}

/**
 * Converts date/time which should be in UTC to timestamp.
 *
 * strtotime uses the default timezone set in PHP which may or may not be UTC.
 *
 * @param $time
 *
 * @return false|int
 */
function fusewp_strtotime_utc($time)
{
    return strtotime($time . ' UTC');
}

/**
 * Check if an admin settings page is FuseWP'
 *
 * @return bool
 */
function fusewp_is_admin_page()
{
    $fwp_admin_pages_slug = array(
        FUSEWP_SETTINGS_SETTINGS_SLUG,
        FUSEWP_SYNC_SETTINGS_SLUG
    );

    return (isset($_GET['page']) && in_array($_GET['page'], $fwp_admin_pages_slug));
}

/**
 * @param $bucket
 * @param $key
 * @param bool $default
 * @param bool $empty
 *
 * @return bool|mixed
 */
function fusewpVar($bucket, $key, $default = false, $empty = false)
{
    if ($empty) {
        return ! empty($bucket[$key]) ? $bucket[$key] : $default;
    }

    return isset($bucket[$key]) ? $bucket[$key] : $default;
}

function fusewpVarObj($bucket, $key, $default = false, $empty = false)
{
    if ($empty) {
        return ! empty($bucket->$key) ? $bucket->$key : $default;
    }

    return isset($bucket->$key) ? $bucket->$key : $default;
}

function fusewpVarPOST($key, $default = false, $empty = false)
{
    if ($empty) {
        return ! empty($_POST[$key]) ? $_POST[$key] : $default;
    }

    return isset($_POST[$key]) ? $_POST[$key] : $default;
}

function fusewpVarGET($key, $default = false, $empty = false)
{
    if ($empty) {
        return ! empty($_GET[$key]) ? $_GET[$key] : $default;
    }

    return isset($_GET[$key]) ? $_GET[$key] : $default;
}

function fusewp_sanitize_key($key)
{
    return str_replace('-', '_', sanitize_key($key));
}

/**
 * @param $integration_id
 *
 * @param bool $is_connected return only connected integrations
 *
 * @return AbstractIntegration[]|AbstractIntegration|false
 */
function fusewp_get_registered_integrations($integration_id = '', $is_connected = false)
{
    return fusewp_cache_transform(sprintf('fusewp_get_registered_integrations_%s_%s', $integration_id, (string)$is_connected), function () use ($integration_id, $is_connected) {
        $integrations = apply_filters('fusewp_registered_integrations', []);

        if ($is_connected) {
            $integrations = array_filter($integrations, function ($value) {
                /** @var IntegrationInterface $value */
                return $value->is_connected();
            });
        }

        if ( ! empty($integration_id)) {
            return fusewpVar($integrations, $integration_id);
        }

        return $integrations;
    });
}

/**
 * Get list of integrations with Sync support.
 *
 * @param string $integration_id
 *
 * @param bool $is_connected return only connected integrations
 *
 * @return AbstractIntegration[]|AbstractIntegration|false
 */
function fusewp_get_registered_sync_integrations($integration_id = '', $is_connected = false)
{
    $bucket = array_filter(fusewp_get_registered_integrations('', $is_connected), function (AbstractIntegration $integration) {
        return in_array(AbstractIntegration::SYNC_SUPPORT, $integration::features_support());
    });

    if ( ! empty($integration_id)) {
        return fusewpVar($bucket, $integration_id);
    }

    return $bucket;
}

/**
 * @param string $source_id
 *
 * @return AbstractSyncSource[]|AbstractSyncSource|false
 */
function fusewp_get_registered_sync_sources($source_id = '')
{
    return fusewp_cache_transform('fusewp_get_registered_sync_sources_' . $source_id, function () use ($source_id) {

        $sources = apply_filters('fusewp_registered_sync_sources', []);

        if ( ! empty($source_id)) {
            return fusewpVar($sources, $source_id);
        }

        return $sources;
    });
}

function fusewp_clean($var, $callback = 'sanitize_text_field')
{
    if (is_array($var)) {
        return array_map('fusewp_clean', $var);
    } else {
        return is_scalar($var) ? call_user_func($callback, $var) : $var;
    }
}

/**
 * @param $cache_key
 * @param $callback
 *
 * @return bool|mixed
 */
function fusewp_cache_transform($cache_key, $callback)
{
    if (is_customize_preview()) return $callback();

    static $cache_transform_bucket = [];

    $result = fusewpVar($cache_transform_bucket, $cache_key);

    if ( ! isset($cache_transform_bucket[$cache_key])) {

        $result = $callback();

        $cache_transform_bucket[$cache_key] = $result;
    }

    return $result;
}

function fusewp_content_http_redirect($myURL)
{
    ?>
    <script type="text/javascript">
        window.location.href = "<?php echo esc_url($myURL);?>"
    </script>
    <meta http-equiv="refresh" content="0; url=<?php echo esc_url($myURL); ?>">
    Please wait while you are redirected...or
    <a href="<?php echo esc_url($myURL); ?>">Click Here</a> if you do not want to wait.
    <?php
}

/**
 * An address a user changed their email to that already belonged to another contact in the integration (eg.
 * HubSpot refused the rename, 409). The user's later email change away from it must not rename that other
 * person's contact to the user's new address, so it's remembered here: a keyed hash, never the address.
 *
 * @param string $integration_id
 * @param string $email
 */
function fusewp_mark_email_not_owned($integration_id, $email)
{
    $hash = fusewp_not_owned_hash($integration_id, $email, true);

    // an option of its own, not a transient: an object cache can't evict it, it doesn't expire, and two jobs
    // marking at once can't overwrite each other.
    if ('' !== $hash) add_option('fusewp_not_owned_' . $hash, 1, '', false);
}

/**
 * The keyed hash of an integration and address (its own key, so a change of WordPress salts doesn't undo it).
 */
function fusewp_not_owned_hash($integration_id, $email, $create_key = false)
{
    $email = strtolower(trim((string)$email));

    if ('' === $email) return '';

    $key = get_option('fusewp_not_owned_key');

    // no key yet: nothing was ever marked.
    if ( ! $key && ! $create_key) return '';

    if ( ! $key) {
        $key = wp_generate_password(64, true, true);
        add_option('fusewp_not_owned_key', $key, '', false);
        $key = get_option('fusewp_not_owned_key'); // another request may have added it first
    }

    return substr(hash_hmac('sha256', $integration_id . '|' . $email, $key), 0, 40);
}

/**
 * Whether an address was marked by fusewp_mark_email_not_owned().
 *
 * @param string $integration_id
 * @param string $email
 *
 * @return bool
 */
function fusewp_is_email_not_owned($integration_id, $email)
{
    $hash = fusewp_not_owned_hash($integration_id, $email);

    return '' !== $hash && (bool)get_option('fusewp_not_owned_' . $hash);
}

/**
 * After an email change renamed a contact: its id, for a day, so another list's job or a retry of that change knows
 * the contact now under the new address is the user's own.
 */
function fusewp_remember_email_rename($integration_id, $old_email, $new_email, $contact_id)
{
    set_transient(fusewp_email_rename_key($integration_id, $old_email, $new_email), (string)$contact_id, DAY_IN_SECONDS);
}

/**
 * An email change found the new address already a contact: marked as not the user's (fusewp_mark_email_not_owned()),
 * unless it's the very contact this change renamed.
 */
function fusewp_email_change_found_contact($integration_id, $old_email, $new_email, $contact_id)
{
    if ((string)get_transient(fusewp_email_rename_key($integration_id, $old_email, $new_email)) !== (string)$contact_id) {
        fusewp_mark_email_not_owned($integration_id, $new_email);
    }
}

function fusewp_email_rename_key($integration_id, $old_email, $new_email)
{
    return 'fusewp_' . $integration_id . '_renamed_' . md5(strtolower($old_email) . '|' . strtolower($new_email));
}

/**
 * An unsubscribe with nothing to remove (not on the list, not in the CRM, no tags on the rule): the job is done, so
 * true, and it's marked ($GLOBALS['fusewp_sync_nothing_to_remove']) so a caller can tell it from a removal.
 *
 * @return true
 */
function fusewp_nothing_to_remove()
{
    $GLOBALS['fusewp_sync_nothing_to_remove'] = true;

    return true;
}

/**
 * Some platforms answer an unsubscribe from a deleted list with success, so a rule pointing at a deleted list looks
 * fine. After an unsubscribe, at most once a day per list, check the list still exists and log it when it doesn't.
 *
 * @param \FuseWP\Core\Integrations\AbstractIntegration $integration
 * @param string $list_id a key of $integration->get_email_list(), which rules and steps pick lists from
 */
function fusewp_warn_if_list_gone($integration, $list_id)
{
    // where the list can't be checked this way: Kit and ConvertKit unsubscribes remove tags (the list is a form);
    // Beehiiv's lists always include "all"; old HubSpot list ids predate the v3_ keys its lists use.
    $skip = apply_filters('fusewp_list_gone_check_skip', ['convertkit', 'convertkit_v4', 'beehiiv'], $integration, $list_id);

    if (in_array($integration->id, (array)$skip, true)) return;

    if ('hubspot' === $integration->id && 0 !== strpos((string)$list_id, 'v3_')) return;

    $hash = md5($integration->id . '|' . $list_id);
    $key  = 'fusewp_list_checked_' . $hash;

    if ('' === (string)$list_id || get_transient($key)) return;

    set_transient($key, 1, DAY_IN_SECONDS);

    $lists = $integration->get_email_list();

    // no lists back is a failed lookup, not proof the list is gone.
    if ( ! is_array($lists) || empty($lists) || isset($lists[$list_id])) {
        delete_transient('fusewp_list_missing_' . $hash);
        return;
    }

    // lists fetched a page at a time can come back short when a page fails: warn when it's missing on two checks.
    if ( ! get_transient('fusewp_list_missing_' . $hash)) {
        set_transient('fusewp_list_missing_' . $hash, 1, 3 * DAY_IN_SECONDS);
        return;
    }

    fusewp_log_error($integration->id, sprintf(
        /* translators: 1: list ID, 2: integration name */
        __('List %1$s no longer exists in %2$s, so removing contacts from it does nothing. Pick another list in the sync rule that uses it.', 'fusewp'),
        $list_id,
        $integration->title
    ));
}

/**
 * @param string $integration_id
 * @param string $error
 *
 * @return void
 */
function fusewp_log_error($integration_id, $error)
{
    if (empty($error)) return;

    global $wpdb;

    $wpdb->insert(
        Core::sync_log_db_table(),
        [
            'error_message' => $error,
            'integration'   => $integration_id,
            'date'          => current_time('mysql', true),
        ],
        [
            '%s',
            '%s',
            '%s'
        ]
    );

    // eg. ConnectionHealth, listening while it checks an integration.
    do_action('fusewp_error_logged', $integration_id, $error);
}

function fusewp_delete_error_log($log_id)
{
    global $wpdb;

    return $wpdb->delete(
        Core::sync_log_db_table(),
        ['id' => $log_id],
        ['%d']
    );
}

function fusewp_delete_all_error_log()
{
    global $wpdb;

    $table = Core::sync_log_db_table();

    return $wpdb->query("DELETE FROM $table");
}

/**
 * @param $template
 * @param $vars
 *
 * @return string|void
 */
function fusewp_render_view($template, $vars = [])
{
    $parentDir = dirname(__FILE__, 2) . '/Admin/SettingsPage/views/';

    $path = $parentDir . $template . '.php';

    extract($vars);
    ob_start();
    require apply_filters('fusewp_render_view', $path, $vars, $template, $parentDir);
    $output = apply_filters('fusewp_render_view_output', ob_get_clean(), $template, $vars, $parentDir);

    return $output;
}

/**
 * @param $source
 *
 * @return bool
 */
function fusewp_sync_rule_source_exists($source)
{
    global $wpdb;

    $table = Core::sync_rule_db_table();

    $result = $wpdb->get_var(
        $wpdb->prepare("SELECT source FROM $table WHERE source = %s", sanitize_text_field($source))
    );

    return ! is_null($result);
}

function fusewp_sync_get_real_source_id($source_id)
{
    return fusewp_cache_transform('fusewp_sync_get_real_source_id_' . $source_id, function () use ($source_id) {
        if (strpos($source_id, '|') !== false) {
            $source_id = fusewpVar(explode('|', $source_id), 0);
        }

        return $source_id;
    });
}

function fusewp_sync_get_source_item_id($source_id)
{
    return fusewp_cache_transform('fusewp_sync_get_source_item_id_' . $source_id, function () use ($source_id) {
        if (strpos($source_id, '|') !== false) {
            return fusewpVar(explode('|', $source_id), 1);
        }

        return false;
    });
}

/**
 * @param int $rule_id
 *
 * @return mixed
 */
function fusewp_sync_get_rule($rule_id)
{
    return fusewp_cache_transform('fusewp_sync_get_rule' . $rule_id, function () use ($rule_id) {

        global $wpdb;

        $table = Core::sync_rule_db_table();

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", absint($rule_id))
        );
    });
}

/**
 * @param int $rule_id
 *
 * @return int|false
 */
function fusewp_sync_delete_rule($rule_id)
{
    global $wpdb;

    $result = $wpdb->delete(
        Core::sync_rule_db_table(),
        ['id' => $rule_id],
        ['%d']
    );

    // its last bulk sync, so a rule given this id later doesn't show it.
    if ($result) {
        foreach (['', '_queued', '_queueing'] as $suffix) delete_option(\FuseWP\Core\Admin\BulkSyncHandler::RULES . absint($rule_id) . $suffix);
    }

    return $result;
}

/**
 * @param string $source
 * @param string $status could either be 'active', 'disabled' or 'any'
 *
 * @return mixed|null
 */
function fusewp_sync_get_rule_by_source($source, $status = 'active')
{
    return fusewp_cache_transform('fusewp_sync_get_rule_by_source_' . $source . '_' . $status, function () use ($source, $status) {

        global $wpdb;

        $table = Core::sync_rule_db_table();

        $sql = "SELECT * FROM {$table} WHERE source = %s";

        $replacement = [sanitize_text_field($source)];

        if ($status !== 'any' && in_array($status, ['active', 'disabled'])) {
            $sql           .= ' AND status = %s';
            $replacement[] = $status;
        }

        return $wpdb->get_row($wpdb->prepare($sql, $replacement), ARRAY_A);
    });
}

/**
 * @param mixed $postedData
 *
 * @return int|WP_Error|false
 */
function fusewp_add_sync_rule_settings($postedData)
{
    if (empty($postedData['fusewp_sync_source'])) {
        return new \WP_Error(
            'fusewp_sync_rule_source_empty',
            esc_html__('No Sync rule source has been selected.', 'fusewp')
        );
    }

    if (fusewp_sync_rule_source_exists($postedData['fusewp_sync_source'])) {

        return new \WP_Error(
            'fusewp_sync_rule_exist',
            esc_html__('Sync rule for the selected source already exist.', 'fusewp')
        );
    }

    global $wpdb;

    $insert = $wpdb->insert(
        Core::sync_rule_db_table(),
        [
            'source'       => sanitize_text_field(fusewpVar($postedData, 'fusewp_sync_source', '')),
            'destinations' => wp_json_encode(fusewp_clean(fusewpVar($postedData, 'fusewp_sync_destinations', ''))),
            'status'       => sanitize_text_field($postedData['sync_status'])
        ],
        [
            '%s',
            '%s',
            '%s'
        ]
    );

    return ! $insert ? false : $wpdb->insert_id;
}

/**
 * @param int $rule_id
 * @param mixed $postedData
 *
 * @return false|int
 */
function fusewp_update_sync_rule_settings($rule_id, $postedData)
{
    global $wpdb;

    $result = $wpdb->update(
        Core::sync_rule_db_table(),
        [
            'source'       => sanitize_text_field(fusewpVar($postedData, 'fusewp_sync_source', '')),
            'destinations' => wp_json_encode(fusewp_clean(fusewpVar($postedData, 'fusewp_sync_destinations', ''))),
            'status'       => sanitize_text_field($postedData['sync_status'])
        ],
        ['id' => intval($rule_id)],
        [
            '%s',
            '%s',
            '%s'
        ],
        ['%d']
    );

    return $result !== false ? $rule_id : $result;
}

/**
 * @param $rule_id
 * @param $status
 *
 * @return bool|int
 */
function fusewp_sync_update_rule_status($rule_id, $status)
{
    global $wpdb;

    if (in_array($status, ['active', 'disabled'])) {

        return $wpdb->update(
            Core::sync_rule_db_table(),
            ['status' => sanitize_text_field($status)],
            ['id' => $rule_id],
            ['%s'],
            ['%d']
        );
    }

    return false;
}

/**
 * Return currently viewed page url with query string.
 *
 * @return string
 */
function fusewp_get_current_url_query_string()
{
    $protocol = 'http://';

    if ((isset($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] == 'on' || $_SERVER['HTTPS'] == 1))
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] == 'https')
    ) {
        $protocol = 'https://';
    }

    $url = $protocol . $_SERVER['HTTP_HOST'];

    $url .= $_SERVER['REQUEST_URI'];

    return esc_url_raw($url);
}

function fusewp_get_ip_address()
{
    $user_ip = '127.0.0.1';

    $keys = array(
        'HTTP_CLIENT_IP',
        'HTTP_X_FORWARDED_FOR',
        'HTTP_X_FORWARDED',
        'HTTP_X_CLUSTER_CLIENT_IP',
        'HTTP_FORWARDED_FOR',
        'HTTP_FORWARDED',
        'REMOTE_ADDR',
    );

    foreach ($keys as $key) {
        // Bail if the key doesn't exists.
        if ( ! isset($_SERVER[$key])) {
            continue;
        }

        if ($key == 'HTTP_X_FORWARDED_FOR' && ! empty($_SERVER[$key])) {
            //to check ip is pass from proxy
            // can include more than 1 ip, first is the public one
            $_SERVER[$key] = explode(',', $_SERVER[$key]);
            $_SERVER[$key] = sanitize_text_field($_SERVER[$key][0]);
        }

        // Bail if the IP is not valid.
        if ( ! filter_var(wp_unslash(trim($_SERVER[$key])), FILTER_VALIDATE_IP)) {
            continue;
        }

        $user_ip = sanitize_text_field($_SERVER[$key]);

        if ($user_ip === '::1') $user_ip = '127.0.0.1';
    }

    return apply_filters('fusewp_ip_address', $user_ip);
}

function fusewp_is_boolean($maybe_bool)
{
    if (is_bool($maybe_bool)) return true;

    if (is_string($maybe_bool)) {
        $maybe_bool = strtolower($maybe_bool);

        $valid_boolean_values = array(
            'false',
            'true',
            '0',
            '1',
        );

        return in_array($maybe_bool, $valid_boolean_values, true);
    }

    if (is_int($maybe_bool)) return in_array($maybe_bool, array(0, 1), true);

    return false;
}

function fusewp_is_valid_data($value)
{
    return fusewp_is_boolean($value) || is_int($value) || is_numeric($value) || ! empty($value);
}

/**
 * Check if HTTP status code is successful.
 *
 * @param int $code
 *
 * @return bool
 */
function fusewp_is_http_code_success($code)
{
    $code = intval($code);

    return $code >= 200 && $code <= 299;
}

/**
 * Return the first record in a provider search result whose email exactly matches the one searched.
 *
 * Provider searches can be fuzzy or decode the query differently, so the first hit is not
 * necessarily the contact for this email. Acting on it could change another person's contact.
 *
 * @param array|object $records
 * @param string $email
 * @param string $field email property/key on each record
 *
 * @return array|object|false
 */
function fusewp_find_record_by_email($records, $email, $field = 'email')
{
    if (empty($records) || ! is_iterable($records) || ! is_string($email) || $email === '') return false;

    foreach ($records as $record) {

        $record_email = is_array($record) ? ($record[$field] ?? '') : ($record->$field ?? '');

        if (is_string($record_email) && strcasecmp(trim($record_email), trim($email)) === 0) {
            return $record;
        }
    }

    return false;
}

/**
 * @param $selected
 * @param $current
 * @param $display
 *
 * @return string|void
 */
function fusewp_selected($selected, $current = true, $display = true)
{
    if (is_array($selected)) {
        $result = in_array($current, $selected) ? ' selected="selected"' : '';
    } else {
        $result = selected($selected, $current, false);
    }

    if ( ! $display) return $result;

    echo esc_html($result);
}

function fusewp_is_premium()
{
    return class_exists('\FuseWP\Libsodium\Libsodium') &&
           defined('FUSEWP_DETACH_LIBSODIUM');
}

/**
 * Check if flag is set or exists.
 *
 * @param string $flag_id
 *
 * @return bool|mixed
 */
function fusewp_is_bulk_sync_flag_exists($flag_id)
{
    return in_array($flag_id, get_option('fusewp_bulk_sync_flag', []));
}

/**
 * Set a bulk sync flag
 *
 * @param string $flag_id
 *
 * @return bool
 */
function fusewp_set_bulk_sync_flag($flag_id)
{
    $old   = get_option('fusewp_bulk_sync_flag', []);
    $old[] = $flag_id;

    return update_option('fusewp_bulk_sync_flag', $old, false);
}

/**
 * Delete a bulk sync flag
 *
 * @param string $flag_id
 *
 * @return bool
 */
function fusewp_delete_bulk_sync_flag($flag_id)
{
    delete_site_option('pand-' . md5('fwp_bulk_sync_notice_' . $flag_id));

    $old = get_option('fusewp_bulk_sync_flag', []);

    return update_option('fusewp_bulk_sync_flag', array_diff($old, [$flag_id]), false);
}

function fusewp_set_time_limit($limit = 0)
{
    if (function_exists('set_time_limit') && false === strpos(ini_get('disable_functions'), 'set_time_limit') && ! ini_get('safe_mode')) {
        @set_time_limit($limit);
    }
}

function fusewp_do_admin_redirect($url)
{
    if ( ! headers_sent()) {
        wp_safe_redirect($url);
        exit;
    }

    fusewp_content_http_redirect($url);
}


/**
 * Return array of countries. Typically for consumption by select dropdown.
 *
 * @param string $iso_type
 *
 * @return array
 */
function fusewp_countries_array($iso_type = 'alpha-2')
{
    return apply_filters('fusewp_countries_array', include(dirname(__FILE__) . '/countries.php'));
}

/**
 * @param $code
 * @param $iso_type
 *
 * @return false|string
 */
function fusewp_country_code_to_name($code, $iso_type = 'alpha-2')
{
    if (empty($code)) return '';

    $countries_array = fusewp_countries_array($iso_type);

    return $countries_array[strtoupper($code)] ?? false;
}

/**
 * Get country code from name.
 *
 * @param $country_name
 * @param string $iso_type
 *
 * @return false|string
 */
function fusewp_country_name_to_code($country_name, $iso_type = 'alpha-2')
{
    if (empty($country_name)) return false;

    $countries_array = fusewp_countries_array($iso_type);

    return array_search($country_name, $countries_array);
}

/**
 * The transient marking a bulk-synced record (its cache key) as done, so a bulk sync run again within the day skips it.
 * Keyed by a generation that clearing them raises: an object cache's copies can't be listed to delete.
 */
function fusewp_bulk_sync_processed_key($cache_key)
{
    return 'fusewp_bsp_' . md5(absint(get_option('fusewp_bulk_sync_processed_gen', 0)) . '|' . $cache_key);
}

/**
 * Forget which records bulk sync processed (Clear bulk sync queue).
 */
function fusewp_clear_bulk_sync_processed()
{
    global $wpdb;

    update_option('fusewp_bulk_sync_processed_gen', absint(get_option('fusewp_bulk_sync_processed_gen', 0)) + 1, false);

    // the old generation's rows, rather than wait for them to expire.
    $wpdb->query($wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like('_transient_fusewp_bsp_') . '%',
        $wpdb->esc_like('_transient_timeout_fusewp_bsp_') . '%'
    ));

    delete_option('fusewp_bulk_sync_processed_cache');
}
