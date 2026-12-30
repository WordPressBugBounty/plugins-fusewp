<?php

namespace FuseWP\Core\Optin;

use FuseWP\Core\Core;

/**
 * Where opt-in consent is kept: one row per email address, holding when, where
 * and from which IP the contact ticked the box. Guests and users alike, so a
 * guest checkout is covered too.
 */
class OptinConsent
{
    protected static $cache = [];

    public function __construct()
    {
        add_filter('wp_privacy_personal_data_exporters', [$this, 'register_exporter']);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'register_eraser']);
    }

    public static function table()
    {
        return Core::optin_consent_db_table();
    }

    public static function create_table_sql($collate)
    {
        $table = self::table();

        return "CREATE TABLE IF NOT EXISTS $table (
                  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                  email varchar(190) NOT NULL,
                  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                  source varchar(100) NOT NULL DEFAULT '',
                  ip_address varchar(45) NOT NULL DEFAULT '',
                  consented_at datetime NOT NULL,
                  PRIMARY KEY (id),
                  UNIQUE KEY email (email)
                ) $collate;";
    }

    /** Hashes of erased addresses: an erased contact no longer counts as an existing one. */
    const ERASED_OPTION = 'fusewp_optin_erased';

    /** The hashes' own key, so new salts don't undo them. */
    const ERASED_KEY_OPTION = 'fusewp_optin_erased_key';

    protected static function normalize($email)
    {
        return strtolower(trim((string)$email));
    }

    /**
     * Whether the address had its data erased. Only a keyed hash is kept, never the address.
     */
    public static function was_erased($email)
    {
        $email = self::normalize($email);

        return '' !== $email && isset(get_option(self::ERASED_OPTION, [])[self::erased_hash($email)]);
    }

    protected static function erased_hash($email)
    {
        $key = get_option(self::ERASED_KEY_OPTION);

        if ( ! $key) {
            $key = wp_generate_password(64, true, true);
            add_option(self::ERASED_KEY_OPTION, $key, '', false);
            $key = get_option(self::ERASED_KEY_OPTION); // another request may have added it first
        }

        return hash_hmac('sha256', $email, $key);
    }

    protected static function mark_erased($email)
    {
        $email = self::normalize($email);

        if ('' === $email || self::was_erased($email)) return false;

        $erased                            = (array)get_option(self::ERASED_OPTION, []);
        $erased[self::erased_hash($email)] = 1;

        return update_option(self::ERASED_OPTION, $erased, false);
    }

    /**
     * Keeps the first consent of an address; a later tick does not overwrite it, but
     * fills in the user ID if the first consent was given before the account existed.
     *
     * @param string $email
     * @param string $source the checkpoint or sync source the box was ticked on
     * @param int $user_id
     *
     * @return bool
     */
    public static function record($email, $source = '', $user_id = 0)
    {
        global $wpdb;

        $email = self::normalize($email);

        if ( ! is_email($email)) return false;

        // a row is bound to an account only for that account's own email. A checkout's billing
        // email can be anyone's: binding it to the buyer (or to whoever owns the address) would
        // put another person's consent, email and IP under that account.
        $user_id = absint($user_id);
        if ($user_id && ( ! ($user = get_userdata($user_id)) || self::normalize($user->user_email) !== $email)) {
            $user_id = 0;
        }

        $existing = self::get($email);

        // a form row only stands for form syncs (see OptinGate). When the same address later
        // consents through a checkout, registration or other checkpoint, that consent replaces it.
        if ( ! empty($existing) && in_array($existing['source'], OptinCheckbox::FORM_SOURCES, true) && ! in_array(sanitize_key($source), OptinCheckbox::FORM_SOURCES, true)) {

            $wpdb->update(
                self::table(),
                [
                    'user_id'      => absint($user_id),
                    'source'       => sanitize_key($source),
                    'ip_address'   => wp_doing_cron() ? '' : (string)fusewp_get_ip_address(),
                    'consented_at' => current_time('mysql', true)
                ],
                ['id' => $existing['id']],
                ['%d', '%s', '%s', '%s'],
                ['%d']
            );

            self::$cache = [];

            do_action('fusewp_optin_consent_recorded', $email, $source, $user_id);

            return true;
        }

        if ( ! empty($existing)) {

            if ($user_id) {
                $wpdb->query($wpdb->prepare(
                    "UPDATE " . self::table() . " SET user_id = %d WHERE email = %s AND user_id = 0",
                    absint($user_id), $email
                ));
            }

            return true;
        }

        // cron and queue workers run outside the visitor's request; their IP is not the contact's.
        $ip = wp_doing_cron() ? '' : (string)fusewp_get_ip_address();

        $inserted = $wpdb->query(
            $wpdb->prepare(
                "INSERT IGNORE INTO " . self::table() . " (email, user_id, source, ip_address, consented_at) VALUES (%s, %d, %s, %s, %s)",
                $email, absint($user_id), sanitize_key($source), $ip, current_time('mysql', true)
            )
        );

        if (false === $inserted) return false;

        // lookups may be cached per ignored-source set; drop them all.
        self::$cache = [];

        do_action('fusewp_optin_consent_recorded', $email, $source, $user_id);

        return true;
    }

    /**
     * @param string $email
     * @param int $user_id also checks the user's current account address
     * @param string[] $ignore_sources rows recorded by these sources don't count
     *
     * @return bool
     */
    public static function has($email, $user_id = 0, $ignore_sources = [])
    {
        global $wpdb;

        $table = self::table();

        $ignore_sources = array_values(array_filter(array_map('sanitize_key', (array)$ignore_sources)));

        $source_clause = '';
        if ( ! empty($ignore_sources)) {
            $source_clause = ' AND source NOT IN (' . implode(',', array_fill(0, count($ignore_sources), '%s')) . ')';
        }

        $cache_suffix = empty($ignore_sources) ? '' : '|' . md5(implode(',', $ignore_sources));

        $emails = array_filter([self::normalize($email)]);

        if ($user_id && ($user = get_userdata($user_id))) {
            $emails[] = self::normalize($user->user_email);
        }

        foreach (array_unique($emails) as $address) {

            $cache_key = $address . $cache_suffix;

            if ( ! isset(self::$cache[$cache_key])) {
                self::$cache[$cache_key] = (bool)$wpdb->get_var(
                    $wpdb->prepare("SELECT id FROM $table WHERE email = %s" . $source_clause, array_merge([$address], $ignore_sources))
                );
            }

            if (self::$cache[$cache_key]) return true;
        }

        // consent is bound to the address it was given for. A row recorded under another address
        // of the same account doesn't count: some account forms change the email without
        // confirming it, which would let an account carry its own consent onto someone else's address.
        return false;
    }

    /**
     * Consent rows of an address, plus those of the account that owns it.
     *
     * @return array[]
     */
    public static function get_all($email)
    {
        global $wpdb;

        $email = self::normalize($email);
        $user  = get_user_by('email', $email);

        return (array)$wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM " . self::table() . " WHERE email = %s OR (user_id > 0 AND user_id = %d)",
                $email, $user ? $user->ID : 0
            ),
            ARRAY_A
        );
    }

    public static function get($email)
    {
        global $wpdb;

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM " . self::table() . " WHERE email = %s", self::normalize($email)),
            ARRAY_A
        );
    }

    /**
     * Removes every consent row of an address and of the account that owns it.
     *
     * @return int rows removed
     */
    public static function withdraw($email)
    {
        global $wpdb;

        $email   = self::normalize($email);
        $removed = 0;

        foreach (self::get_all($email) as $row) {
            $removed += (int)$wpdb->delete(self::table(), ['id' => $row['id']], ['%d']);
        }

        self::$cache = [];

        do_action('fusewp_optin_consent_withdrawn', $email);

        return $removed;
    }

    public function register_exporter($exporters)
    {
        $exporters['fusewp-optin-consent'] = [
            'exporter_friendly_name' => esc_html__('FuseWP Opt-in Consent', 'fusewp'),
            'callback'               => function ($email) {

                $data = [];

                // only the requester's own address: rows bound to their account by an older
                // version can hold someone else's email and IP.
                $row = self::get($email);

                foreach (array_filter([$row]) as $row) {
                    $data[] = [
                        'group_id'    => 'fusewp-optin-consent',
                        'group_label' => esc_html__('Newsletter Opt-in Consent', 'fusewp'),
                        'item_id'     => 'fusewp-optin-consent-' . $row['id'],
                        'data'        => [
                            ['name' => esc_html__('Email', 'fusewp'), 'value' => $row['email']],
                            ['name' => esc_html__('Consented on', 'fusewp'), 'value' => $row['consented_at'] . ' UTC'],
                            ['name' => esc_html__('Where', 'fusewp'), 'value' => $row['source']],
                            ['name' => esc_html__('IP address', 'fusewp'), 'value' => $row['ip_address']],
                        ]
                    ];
                }

                return ['data' => $data, 'done' => true];
            }
        ];

        return $exporters;
    }

    public function register_eraser($erasers)
    {
        $erasers['fusewp-optin-consent'] = [
            'eraser_friendly_name' => esc_html__('FuseWP Opt-in Consent', 'fusewp'),
            'callback'             => function ($email) {

                $removed = self::withdraw($email);

                // or "Existing Contacts" would let an older account or guest order sync again.
                $marked = self::mark_erased($email) || self::was_erased($email);

                return [
                    'items_removed'  => $removed > 0,
                    'items_retained' => $marked,
                    'messages'       => $marked ? [esc_html__('FuseWP keeps a one-way hash of the address so it is not synced again without new consent.', 'fusewp')] : [],
                    'done'           => true
                ];
            }
        ];

        return $erasers;
    }

    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }
}
