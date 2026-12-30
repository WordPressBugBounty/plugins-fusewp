<?php

namespace FuseWP\Core\Sync\Sources;

use FuseWP\Core\Integrations\IntegrationInterface;
use FuseWP\Core\QueueManager\QueueManager;

abstract class AbstractSyncSource
{
    const SUBSCRIBE_ACTION = 'subscribe_action';

    const UNSUBSCRIBE_ACTION = 'unsubscribe_action';

    public $id;

    public $title;

    protected $subscribe_bucket = [];

    protected $unsubscribe_bucket = [];

    /** [user id, old email] while a profile update is synced (see the fusewp_profile_update listener). */
    protected $profile_update_old_email = null;

    /** A status no destination uses: unsubscribes from every status list and every "Any" list. */
    const DELETED_STATUS = 'fusewp_deleted';

    public function __construct()
    {
        add_filter('fusewp_registered_sync_sources', [$this, 'register_source']);
        add_filter('fusewp_sync_mappable_data', [$this, 'get_custom_profile_fields']);
        add_filter('fusewp_get_mapping_user_data_entity', [$this, 'get_mapping_custom_user_data'], 10, 4);

        add_action('fusewp_profile_update', function ($user_id, $old_email_address = '') {

            if ( ! $user_id || ! is_numeric($user_id)) return;

            $is_enabled = apply_filters('fusewp_enable_sync_on_profile_update', fusewp_get_settings('enable_external_profile_update_sync') == 'yes', $this->id, $user_id);

            if ($is_enabled) {

                static $cache = [];
                if ( ! isset($cache[$user_id])) {
                    // while this runs, subscribe jobs for this user carry the old email, so the CRM updates the
                    // contact instead of adding a second one under the new address.
                    $this->profile_update_old_email = [$user_id, (string)$old_email_address];
                    try {
                        $this->sync_on_update($user_id);
                    } finally {
                        $this->profile_update_old_email = null;
                    }
                    $cache[$user_id] = true;
                }
            }
        }, 10, 2);
    }

    /**
     * @param $wp_user_or_id
     * @param $extras
     *
     * @return MappingUserDataEntity
     */
    public function get_mapping_user_data($wp_user_or_id, $extras = [])
    {
        $user = $wp_user_or_id;

        if ( ! $wp_user_or_id instanceof \WP_user) {
            $user = get_userdata($wp_user_or_id);
        }

        $loadable_data = [];

        $user_id = 0;

        if ($user instanceof \WP_user) {

            $loadable_data = apply_filters('fusewp_sync_user_values', [
                'user_email'      => $user->user_email,
                'first_name'      => $user->first_name,
                'last_name'       => $user->last_name,
                'description'     => $user->description,
                'user_url'        => $user->user_url,
                'user_login'      => $user->user_login,
                'display_name'    => $user->display_name,
                'nickname'        => $user->nickname,
                'user_nicename'   => $user->user_nicename,
                'user_id'         => $user->ID,
                'locale'          => $user->locale,
                'role'            => is_array($user->roles) ? reset($user->roles) : '',
                'user_registered' => $user->user_registered,
                'ip_address'      => fusewp_get_ip_address()
            ], $wp_user_or_id);

            $user_id = $user->ID;
        }

        return new MappingUserDataEntity($user_id, $loadable_data, $extras);
    }

    public function get_custom_profile_fields($fields)
    {
        return $fields;
    }

    public function get_mapping_custom_user_data($value, $field_id, $wp_user_id, $extras)
    {
        return $value;
    }

    public function sync_on_update($user_id)
    {

    }

    public function register_source($sources)
    {
        // register this instance: building a new one here ran its constructor,
        // which hooked the plugin's events again every time the list was built.
        if ( ! isset($sources[$this->id])) $sources[$this->id] = $this;

        return $sources;
    }

    abstract function get_source_items();

    abstract function get_destination_items();

    abstract function get_destination_item_label();

    abstract function get_rule_information();

    abstract static function get_instance();

    /**
     * User record/data to bulk sync
     *
     * @param string $source_item_id
     * @param int $paged
     * @param int $number
     *
     * @return array
     */
    abstract public function get_bulk_sync_data($source_item_id, $paged, $number);

    /**
     * @param array $item queue item
     *
     * @return void
     */
    abstract public function bulk_sync_handler($item);

    public static function filter_out_fusewpEmail_from_custom_fields_array($custom_fields)
    {
        if ( ! isset($custom_fields["field_values"]) || ! is_array($custom_fields["field_values"])) return $custom_fields;

        // FuseWP-only mappings (lead email, opt-in consent) are never sent to the integration.
        foreach (['fusewpEmail', 'fusewpConsent'] as $fusewp_field) {

            $index = array_search($fusewp_field, $custom_fields["field_values"]);

            if ($index !== false) {
                unset($custom_fields["mappable_data"][$index]);
                unset($custom_fields["mappable_data_types"][$index]);
                unset($custom_fields["field_values"][$index]);
            }
        }

        // Re-index the arrays to ensure consecutive numeric keys
        $custom_fields["mappable_data"]       = array_values($custom_fields["mappable_data"] ?? []);
        $custom_fields["mappable_data_types"] = array_values($custom_fields["mappable_data_types"] ?? []);
        $custom_fields["field_values"]        = array_values($custom_fields["field_values"]);

        return $custom_fields;
    }

    public function do_sync_execution($rule, $status, $user_id, $extras = [])
    {
        if (is_null($rule)) return;

        $email_address = '';

        // some integration eg woo guest checkout passes email address as $user_id
        if (is_numeric($user_id)) {
            $user = get_userdata($user_id);
        } else {
            $user          = get_user_by('email', $user_id);
            $email_address = $user_id;
        }

        $user_data = $this->get_mapping_user_data($user, $extras);

        $email_address = ! empty($email_address) ? $email_address : $user_data->get('user_email');

        $email_address = apply_filters('fusewp_sync_email_address', $email_address, $rule, $user_id, $extras);

        $old_email_address = $this->get_profile_update_old_email($user_id, $email_address);

        $destinations = fusewpVar($rule, 'destinations', [], true);

        if ( ! empty($destinations) && is_string($destinations)) {
            $destinations = json_decode($destinations, true);
        }

        // order-based sources: the statuses this same order/booking has held. null when the
        // source doesn't track them (user-based sources), which keeps the plain behaviour.
        $status_history = $status === 'any' ? null : $this->get_status_history($extras);

        if (is_array($destinations) && ! empty($destinations)) {

            foreach ($destinations as $destination) {

                if (empty($destination['destination_item'])) continue;

                $integration = fusewpVar($destination, 'integration', '', true);

                if ( ! empty($integration)) {

                    $integration = fusewp_get_registered_sync_integrations($integration);

                    if ( ! is_object($integration)) continue;

                    $sync_action = $integration->get_sync_action();

                    if ($integration instanceof IntegrationInterface) {

                        $list_id = fusewpVar($destination, $sync_action::EMAIL_LIST_FIELD_ID, '');

                        $bucket_key = md5(sprintf('%s:%s:%s:%s', $this->id, $sync_action->get_integration_id(), $list_id, $email_address));

                        // The "any" pass only feeds "Any status" destinations; skip status-specific
                        // ones here to avoid queuing an unsubscribe that races the real subscribe.
                        if ($status === 'any' && $destination['destination_item'] !== 'any') {
                            continue;
                        }

                        // the item (eg. an affiliate) was deleted: leave the "Any" lists too.
                        if ($destination['destination_item'] == 'any' && $status === self::DELETED_STATUS) {

                            $this->unsubscribe_bucket[] = [
                                'bucket_key' => $bucket_key,
                                'payload'    => [
                                    'action'                => 'unsubscribe_user',
                                    'source_id'             => $this->id,
                                    'rule_id'               => $rule['id'],
                                    'destination'           => $destination,
                                    'integration'           => $sync_action->get_integration_id(),
                                    'mappingUserDataEntity' => $user_data,
                                    'extras'                => $extras,
                                    'list_id'               => $list_id,
                                    'email_address'         => $email_address
                                ]
                            ];

                            continue;
                        }

                        // "Any status" means every customer: a record never paid or still pending doesn't join it.
                        if ($destination['destination_item'] == 'any' && ! $this->counts_for_any_status($extras)) continue;

                        if ($destination['destination_item'] == 'any') {

                            $this->subscribe_bucket[] = [
                                'bucket_key' => $bucket_key,
                                'payload'    => [
                                    'action'                => 'subscribe_user',
                                    'source_id'             => $this->id,
                                    'rule_id'               => $rule['id'],
                                    'destination'           => $destination,
                                    'integration'           => $sync_action->get_integration_id(),
                                    'mappingUserDataEntity' => $user_data,
                                    'extras'                => $extras,
                                    'list_id'               => $list_id,
                                    'email_address'         => $email_address,
                                    'old_email_address'     => $old_email_address
                                ]
                            ];

                            continue;
                        }

                        if ($destination['destination_item'] != $status) {

                            // only leave a status list this same order was in. Otherwise another order
                            // placed with the same email (eg. an unpaid guest order) would remove the
                            // customer from lists their own orders put them on.
                            if (is_array($status_history) && ! in_array((string)$destination['destination_item'], $status_history, true)) {
                                continue;
                            }

                            $this->unsubscribe_bucket[] = [
                                'bucket_key' => $bucket_key,
                                'payload'    => [
                                    'action'                => 'unsubscribe_user',
                                    'source_id'             => $this->id,
                                    'rule_id'               => $rule['id'],
                                    'destination'           => $destination,
                                    'integration'           => $sync_action->get_integration_id(),
                                    'mappingUserDataEntity' => $user_data,
                                    'extras'                => $extras,
                                    'list_id'               => $list_id,
                                    'email_address'         => $email_address
                                ]
                            ];

                        } else {

                            $this->subscribe_bucket[] = [
                                'bucket_key' => $bucket_key,
                                'payload'    => [
                                    'action'                => 'subscribe_user',
                                    'source_id'             => $this->id,
                                    'rule_id'               => $rule['id'],
                                    'destination'           => $destination,
                                    'integration'           => $sync_action->get_integration_id(),
                                    'mappingUserDataEntity' => $user_data,
                                    'extras'                => $extras,
                                    'list_id'               => $list_id,
                                    'email_address'         => $email_address,
                                    'old_email_address'     => $old_email_address
                                ]
                            ];
                        }
                    }
                }
            }
        }

        if ($status !== 'any' && $status !== self::DELETED_STATUS) $this->add_status_history($extras, $status);

        $this->process_subscribe_unsubscribe_actions();
    }

    /**
     * Whether the record (an order, subscription or membership in $extras) joins the rule's "Any status" lists.
     * Sources leave out records that were never paid or are still pending.
     *
     * @param mixed $extras
     */
    protected function counts_for_any_status($extras)
    {
        return true;
    }

    /**
     * The user's email just changed (a profile update): subscribe jobs carry the old one for the CRM to update.
     *
     * @return string the old email while sync_on_update() runs for this user, '' otherwise.
     */
    protected function get_profile_update_old_email($user_id, $email_address)
    {
        [$updated_user, $old_email] = $this->profile_update_old_email ?? [0, ''];

        return $updated_user && $updated_user == $user_id && $old_email && 0 !== strcasecmp($old_email, (string)$email_address) ? $old_email : '';
    }

    /**
     * Leaves the lists of a rule the user no longer belongs to (eg. the old level after a level change), except
     * lists that one of $keep_rules (the new level's rule, the "Any" rule) also syncs to: unsubscribes run before
     * subscribes, so leaving a shared list would drop the person, or with double opt-in leave them unsubscribed.
     *
     * @param array|null $rule the rule to leave
     * @param array $keep_rules rules the user still belongs to
     * @param int $user_id
     * @param mixed $extras
     */
    protected function leave_rule($rule, $keep_rules, $user_id, $extras = [])
    {
        if (empty($rule)) return;

        $kept_lists = [];

        foreach ($keep_rules as $keep_rule) {
            foreach ($this->rule_destinations($keep_rule) as $destination) {
                $kept_lists[] = $this->destination_list_key($destination);
            }
        }

        $destinations = array_values(array_filter($this->rule_destinations($rule), function ($destination) use ($kept_lists) {
            return ! in_array($this->destination_list_key($destination), $kept_lists, true);
        }));

        if (empty($destinations)) return;

        $rule['destinations'] = $destinations;

        $this->do_sync_execution($rule, self::DELETED_STATUS, $user_id, $extras);
    }

    /**
     * The items (courses, levels, groups) a bulk sync covers: the one picked, or every item for an "Any" rule.
     *
     * @return int[]
     */
    protected function bulk_sync_item_ids($source_item_id)
    {
        static $cache = [];

        if ('any' !== $source_item_id) return [absint($source_item_id)];

        if ( ! isset($cache[$this->id])) {
            $cache[$this->id] = array_map('absint', array_filter(array_keys((array)$this->get_source_items()), 'is_numeric'));
        }

        return $cache[$this->id];
    }

    /**
     * @param array|null $rule
     *
     * @return array the rule's destinations, decoded.
     */
    protected function rule_destinations($rule)
    {
        $destinations = fusewpVar($rule, 'destinations', [], true);

        if ( ! empty($destinations) && is_string($destinations)) {
            $destinations = json_decode($destinations, true);
        }

        return is_array($destinations) ? $destinations : [];
    }

    /**
     * The integration and list a destination syncs to, eg. "mailchimp|abc123". '' when the integration is gone.
     */
    protected function destination_list_key($destination)
    {
        $integration = fusewp_get_registered_sync_integrations(fusewpVar($destination, 'integration', '', true));

        if ( ! is_object($integration) || ! method_exists($integration, 'get_sync_action')) return '';

        $sync_action = $integration->get_sync_action();

        return $sync_action->get_integration_id() . '|' . fusewpVar($destination, $sync_action::EMAIL_LIST_FIELD_ID, '');
    }

    /**
     * Statuses the order or booking in $extras has been synced with, for order-based sources.
     *
     * @param mixed $extras
     *
     * @return string[]|null null when the source doesn't track a status history.
     */
    protected function get_status_history($extras)
    {
        return null;
    }

    /**
     * @param mixed $extras
     * @param string $status
     */
    protected function add_status_history($extras, $status)
    {
    }

    public function process_subscribe_unsubscribe_actions()
    {
        if (empty($this->subscribe_bucket) && empty($this->unsubscribe_bucket)) return;

        $subscribe_bucket_keys = wp_list_pluck($this->subscribe_bucket, 'bucket_key');

        // any unsubscribe action from a list that is in subscribe action bucket (which will resubscribe them again) is removed
        // to avoid unsubscription (by unsubscribe actions bucket) and re-subscription (by subscribe actions bucket)
        $filtered_unsubscribe_bucket = array_reduce($this->unsubscribe_bucket, function ($carry, $item) use ($subscribe_bucket_keys) {
            if ( ! in_array($item['bucket_key'], $subscribe_bucket_keys)) {
                $carry[] = $item;
            }

            return $carry;
        }, []);

        if (is_array($filtered_unsubscribe_bucket) && ! empty($filtered_unsubscribe_bucket)) {
            foreach ($filtered_unsubscribe_bucket as $item) {
                QueueManager::push($item['payload']);
            }
        }

        if (is_array($this->subscribe_bucket) && ! empty($this->subscribe_bucket)) {
            foreach ($this->subscribe_bucket as $item) {
                QueueManager::push($item['payload'], 5, 1);
            }
        }

        // empty after processing
        $this->subscribe_bucket   = [];
        $this->unsubscribe_bucket = [];
    }

    public function get_source_data()
    {
        $source      = fusewpVarPOST('source', $GLOBALS['fusewp_sync_rule_source_id'] ?? '', true);
        $source_item = fusewpVarPOST('source_item', $GLOBALS['fusewp_sync_rule_source_item_id'] ?? '', true);

        return [$source, $source_item];
    }
}
