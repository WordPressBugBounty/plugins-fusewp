<?php

namespace FuseWP\Core\Integrations;

use FuseWPVendor\PAnD as PAnD;

if ( ! defined('ABSPATH')) {
    exit;
}

/**
 * Whether each set-up integration actually works: a real request to the
 * platform (check_connection(), by default fetching its lists), any error
 * logged for it during that request counting as broken. A saved API key or
 * token alone isn't "working".
 *
 * Results are kept in the fusewp_connection_health option (id => ok, error,
 * at). Checked when the Integrations screen shows a result older than an hour
 * (over AJAX, one integration at a time) and when its status badge is clicked. While one is
 * broken an admin notice on FuseWP's pages says so.
 */
class ConnectionHealth
{
    const OPTION = 'fusewp_connection_health';
    const STALE = HOUR_IN_SECONDS;
    const NONCE = 'fusewp_connection_check';

    /** @var bool a check is running: the errors it logs are its own */
    protected static $checking = false;

    public static function init()
    {
        add_action('wp_ajax_fusewp_connection_check', [__CLASS__, 'ajax_check']);
        add_action('fusewp_admin_notices', [__CLASS__, 'notice']);

        // new credentials: what was known about them is no longer.
        add_action('update_option_' . FUSEWP_SETTINGS_DB_OPTION_NAME, [__CLASS__, 'forget_changed'], 10, 2);

        // a real sync failed: check it again on the next Integrations visit instead of up to an hour later.
        add_action('fusewp_error_logged', [__CLASS__, 'forget_on_error'], 10, 1);
    }

    /**
     * An error logged outside a check: forget a "working" result so it's checked again. Not marked broken,
     * one failed sync may be a passing error.
     */
    public static function forget_on_error($id)
    {
        if (self::$checking || ! is_string($id) || '' === $id) return;

        $all = self::all();

        if (empty($all[$id]['ok'])) return;

        unset($all[$id]);

        self::save($all);
    }

    /**
     * Check one integration now and keep the result.
     *
     * @param AbstractIntegration $integration
     *
     * @return array ok (bool), error (string), at (timestamp)
     */
    public static function check($integration)
    {
        $result = ['ok' => true, 'error' => '', 'at' => time()];

        if ( ! $integration->is_connected()) {
            $result = ['ok' => false, 'error' => __('Not set up.', 'fusewp'), 'at' => time()];
        } else {

            $errors = [];
            $listen = function ($id, $error) use ($integration, &$errors) {
                if ($id === $integration->id) $errors[] = (string)$error;
            };

            add_action('fusewp_error_logged', $listen, 10, 2);

            self::$checking = true;

            try {
                $answer = $integration->check_connection();

                if (is_wp_error($answer)) $errors[] = $answer->get_error_message();

            } catch (\Throwable $e) {
                $message = $e->getMessage();
                // some platforms refuse with an empty body: its status is all there is to say.
                if ('' === trim(wp_strip_all_tags($message))) {
                    /* translators: %s: HTTP status code */
                    $message = $e->getCode() ? sprintf(__('The request was refused (HTTP %s).', 'fusewp'), $e->getCode()) : __('The request failed.', 'fusewp');
                }
                $errors[] = $message;
            } finally {
                self::$checking = false;
                remove_action('fusewp_error_logged', $listen, 10);
            }

            if ($errors) $result = ['ok' => false, 'error' => self::readable(end($errors)), 'at' => time()];
        }

        $all                   = self::all();
        $all[$integration->id] = $result;

        self::save(self::prune($all));

        return $result;
    }

    /**
     * Without the integrations no longer set up (or no longer registered): nothing to show for them.
     */
    protected static function prune($all)
    {
        foreach (array_keys($all) as $id) {
            $integration = fusewp_get_registered_integrations($id);

            if ( ! is_object($integration) || ! $integration->is_connected()) unset($all[$id]);
        }

        return $all;
    }

    protected static function save($all)
    {
        if (empty($all)) {
            delete_option(self::OPTION);
        } else {
            update_option(self::OPTION, $all, false);
        }
    }

    /**
     * An error as logged ("Class::method:{json…}") made short enough to show: a JSON body from the
     * platform is replaced by the message in it.
     */
    protected static function readable($error)
    {
        $error = trim(preg_replace('/^[\w\\\\]+::\w+:\s*/', '', wp_strip_all_tags($error)));

        $message = self::json_message($error);

        if (is_string($message) && '' !== $message) $error = $message;

        if ('' === $error) $error = __('The request failed.', 'fusewp');

        return mb_strlen($error) > 300 ? mb_substr($error, 0, 300) . '…' : $error;
    }

    /**
     * The human message in a decoded error body, looked for under the keys platforms use (nested too, and
     * inside a JSON string, eg. a token refresh's "data").
     */
    protected static function json_message($data, $depth = 0)
    {
        if ($depth > 4) return null;

        if (is_string($data)) {
            $data  = trim(wp_strip_all_tags($data));
            $start = strpos($data, '{');
            $end   = strrpos($data, '}');

            if (false !== $start && $end > $start) {
                $body  = json_decode(html_entity_decode(substr($data, $start, $end - $start + 1)), true);
                $inner = self::json_message($body, $depth + 1);

                if ($inner) return $inner;

                // not a body with a message in it: keep the text before it ("… Raw Provider API response:").
                $before = trim(preg_replace('/\s*Raw Provider API response\s*$/i', '', rtrim(substr($data, 0, $start), " :\t\n")));

                if ('' !== $before) $data = $before;
            }

            return '' === $data ? null : $data;
        }

        if ( ! is_array($data)) return null;

        foreach (['error_description', 'message', 'detail', 'title', 'codeDescription', 'error', 'errors', 'data'] as $key) {
            if ( ! isset($data[$key])) continue;

            $value = $data[$key];

            if (is_array($value) && isset($value[0])) $value = $value[0];

            $message = self::json_message($value, $depth + 1);

            if ($message) return $message;
        }

        return null;
    }

    /**
     * @return array id => result, for the integrations checked so far.
     */
    public static function all()
    {
        return (array)get_option(self::OPTION, []);
    }

    /**
     * The kept result of an integration, or null when unknown or older than an hour.
     */
    public static function get($id)
    {
        $result = fusewpVar(self::all(), $id);

        return is_array($result) && time() - absint($result['at']) < self::STALE ? $result : null;
    }

    /**
     * Settings saved: forget the integrations whose settings changed or that are no longer set up (their
     * settings emptied, eg. disconnected). Read from $new: get_settings() keeps the old ones for this request.
     */
    public static function forget_changed($old, $new)
    {
        $all = self::all();

        foreach (array_keys($all) as $id) {
            $settings = fusewpVar((array)$new, $id);

            if (empty($settings) || fusewpVar((array)$old, $id) !== $settings) unset($all[$id]);
        }

        self::save($all);
    }

    public static function ajax_check()
    {
        if ( ! current_user_can('manage_options') || ! check_ajax_referer(self::NONCE, 'nonce', false)) {
            wp_send_json_error(['message' => __('You do not have permission to do this.', 'fusewp')], 403);
        }

        $integration = fusewp_get_registered_integrations(sanitize_key((string)fusewpVarPOST('id')));

        if ( ! is_object($integration)) wp_send_json_error(['message' => __('Unknown integration.', 'fusewp')]);

        wp_send_json_success(self::check($integration));
    }

    /**
     * One notice on FuseWP's pages naming the set-up integrations found broken (with the error when only one).
     */
    public static function notice()
    {
        $broken = [];

        foreach (self::all() as $id => $result) {

            $integration = fusewp_get_registered_integrations($id);

            if ( ! empty($result['ok']) || ! is_object($integration) || ! $integration->is_connected()) continue;

            $broken[$id] = ['title' => $integration->title, 'error' => (string)$result['error']];
        }

        if (empty($broken)) return;

        // dismissed for a day; another integration breaking, or a different error, shows it again straight away.
        $notice_id = sprintf('fwp_health_%s-1', substr(md5(wp_json_encode($broken)), 0, 12));

        if ( ! PAnD::is_admin_notice_active($notice_id)) return;

        $link = '<a href="' . esc_url(FUSEWP_SETTINGS_GENERAL_SETTINGS_PAGE) . '">' . esc_html__('Settings › Integrations', 'fusewp') . '</a>';

        if (1 === count($broken)) {
            $one     = reset($broken);
            $message = sprintf(
                /* translators: 1: integration, 2: the error, 3: link to the settings */
                esc_html__('%1$s isn\'t working: %2$s. Reconnect it, or check its settings, under %3$s.', 'fusewp'),
                '<strong>' . esc_html($one['title']) . '</strong>',
                esc_html(rtrim($one['error'], '.')),
                $link
            );
        } else {
            $message = sprintf(
                /* translators: 1: number of integrations, 2: their names, 3: link to the settings */
                esc_html__('%1$s integrations aren\'t working: %2$s. Hover over their status under %3$s to see why, then reconnect them or check their settings.', 'fusewp'),
                number_format_i18n(count($broken)),
                '<strong>' . implode('</strong>, <strong>', array_map('esc_html', wp_list_pluck($broken, 'title'))) . '</strong>',
                $link
            );
        }

        printf('<div data-dismissible="%s" class="notice notice-error is-dismissible"><p>%s</p></div>', esc_attr($notice_id), $message);
    }
}
