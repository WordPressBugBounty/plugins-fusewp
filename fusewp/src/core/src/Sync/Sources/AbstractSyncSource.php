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

    public function __construct()
    {
        add_filter('fusewp_registered_sync_sources', [$this, 'register_source']);
        add_filter('fusewp_sync_mappable_data', [$this, 'get_custom_profile_fields']);
        add_filter('fusewp_get_mapping_user_data_entity', [$this, 'get_mapping_custom_user_data'], 10, 4);

        add_action('fusewp_profile_update', function ($user_id) {

            if ( ! $user_id || ! is_numeric($user_id)) return;

            $is_enabled = apply_filters('fusewp_enable_sync_on_profile_update', fusewp_get_settings('enable_external_profile_update_sync') == 'yes', $this->id, $user_id);

            if ($is_enabled) {

                static $cache = [];
                if ( ! isset($cache[$user_id])) {
                    $this->sync_on_update($user_id);
                    $cache[$user_id] = true;
                }
            }
        });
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

        if ( ! is_a($wp_user_or_id, '\WP_user')) {
            $user = get_userdata($wp_user_or_id);
        }

        $loadable_data = [];

        $user_id = 0;

        if (is_a($user, '\WP_user')) {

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
        $sources[$this->id] = new static();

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

                    $sync_action = $integration->get_sync_action();

                    if ($integration instanceof IntegrationInterface) {

                        $list_id = fusewpVar($destination, $sync_action::EMAIL_LIST_FIELD_ID, '');

                        $bucket_key = md5(sprintf('%s:%s:%s:%s', $this->id, $sync_action->get_integration_id(), $list_id, $email_address));

                        // The "any" pass only feeds "Any status" destinations; skip status-specific
                        // ones here to avoid queuing an unsubscribe that races the real subscribe.
                        if ($status === 'any' && $destination['destination_item'] !== 'any') {
                            continue;
                        }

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
                                    'email_address'         => $email_address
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
                                    'email_address'         => $email_address
                                ]
                            ];
                        }
                    }
                }
            }
        }

        if ($status !== 'any') $this->add_status_history($extras, $status);

        $this->process_subscribe_unsubscribe_actions();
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
