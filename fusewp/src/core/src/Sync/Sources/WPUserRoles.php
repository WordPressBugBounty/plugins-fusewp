<?php

namespace FuseWP\Core\Sync\Sources;

use FuseWP\Core\Integrations\IntegrationInterface;
use FuseWP\Core\QueueManager\QueueManager;

class WPUserRoles extends AbstractSyncSource
{
    public function __construct()
    {
        $this->title = esc_html__('User Roles', 'fusewp');

        $this->id = 'wp_user_roles';

        parent::__construct();

        // priority 9999 so user meta by other plugins must have been saved
        add_action('user_register', [$this, 'user_register_callback'], 9999);

        add_action('profile_update', [$this, 'profile_update_callback'], 10, 2);

        add_action('delete_user', [$this, 'delete_user_callback'], 20);

        add_action('add_user_role', function ($user_id, $role) {
            $this->sync_user($user_id, self::SUBSCRIBE_ACTION, '', false, $role);
        }, 99, 2);

        add_action('remove_user_role', function ($user_id, $role) {
            $this->sync_user($user_id, self::UNSUBSCRIBE_ACTION, '', false, $role);
        }, 99, 2);

        add_action('set_user_role', function ($user_id, $role, $old_roles) {

            $this->sync_user($user_id, self::SUBSCRIBE_ACTION, '', false, $role);

            if (is_array($old_roles) && ! empty($old_roles)) {
                foreach ($old_roles as $old_role) {
                    $this->sync_user($user_id, self::UNSUBSCRIBE_ACTION, '', false, $old_role);
                }
            }

        }, 99, 3);

        add_filter('fusewp_sync_queue_should_process', [$this, 'still_has_role'], 10, 2);
    }

    /**
     * A subscribe queued while the user had a role, eg. by a profile save just before a membership plugin swaps the
     * role, is skipped if the role is gone by the time it runs. The queue drops it for a newer unsubscribe, but only
     * among the jobs it looks at, so a busy queue could still run it after the unsubscribe.
     *
     * @param bool $should_process
     * @param array $item queue job
     *
     * @return bool
     */
    public function still_has_role($should_process, $item)
    {
        if ( ! $should_process || fusewpVar($item, 'source_id') != $this->id || fusewpVar($item, 'action') != 'subscribe_user') return $should_process;

        $role    = $item['destination']['destination_item'] ?? '';
        $user_id = $item['extras']->ID ?? 0;

        // an email change still runs: skipped, the contact would keep the old address.
        if ('' === $role || 'any' === $role || ! $user_id || '' !== SyncQueueHandler::old_email_to_send($item)) return $should_process;

        $user = get_userdata($user_id);

        // the user is gone (their deletion queued the unsubscribe), or no longer has the role.
        if ($user && in_array($role, (array)apply_filters('fusewp_user_sync_roles', $user->roles, $user_id, self::SUBSCRIBE_ACTION), true)) return true;

        do_action('fusewp_sync_skipped', $item, $user ? 'role_removed' : 'user_deleted');

        return false;
    }

    public function user_register_callback($user_id)
    {
        remove_action('profile_update', [$this, 'profile_update_callback'], 10, 2);

        $this->sync_user($user_id, self::SUBSCRIBE_ACTION);
    }

    public function profile_update_callback($user_id, $old_user_data)
    {
        $user = get_userdata($user_id);

        // only a changed email is an "old email": one that didn't change would also make the job look like a
        // rename, which the queue's dedupe never removes.
        $old_email = $user && 0 !== strcasecmp($old_user_data->user_email, $user->user_email) ? $old_user_data->user_email : '';

        $this->sync_user($user_id, self::SUBSCRIBE_ACTION, $old_email);

        do_action('fusewp_profile_update', $user_id, $old_email);
    }

    public function delete_user_callback($user_id)
    {
        $this->sync_user($user_id, self::UNSUBSCRIBE_ACTION);
    }

    public function unsubscribe_action_callback($user_id)
    {
        $this->sync_user($user_id, self::UNSUBSCRIBE_ACTION);
    }

    public function get_source_items()
    {
        return false;
    }

    public function get_destination_items()
    {
        $roles = get_editable_roles();

        $bucket = ['any' => esc_html__('Any Roles', 'fusewp')];
        foreach ($roles as $role_id => $role) {
            $bucket[$role_id] = $role['name'];
        }

        return $bucket;
    }

    public function get_destination_item_label()
    {
        return esc_html__('User Role', 'fusewp');
    }

    public function get_rule_information()
    {
        return '<p>' . sprintf(
                esc_html__('Sync WordPress users with your email marketing software based on their registered user roles. Changes to user profile information are automatically synced as well. And if a user is deleted, they are automatically unsubscribed. %sLearn more%s', 'fusewp'),
                '<a target="_blank" href="https://fusewp.com/article/sync-wordpress-users-email-list-based-on-user-roles/">', '</a>'
            ) . '</p>';
    }

    /**
     * @param int $user_id
     * @param string $action subscribe or unsubscribe action
     * @param string $old_email_address old user email address
     * @param bool $force_sync
     * @param string $role the user role to based subscribing/unsubscribing on
     *
     * @return void
     */
    public function sync_user($user_id, $action = self::SUBSCRIBE_ACTION, $old_email_address = '', $force_sync = false, $role = '')
    {
        if (empty($user_id)) return;

        if ($force_sync === false) {

            static $cache_bucket = [];

            $cache_key = implode(':', func_get_args());

            if (isset($cache_bucket[$cache_key])) return;

            $cache_bucket[$cache_key] = true;
        }

        $user = get_userdata($user_id);

        if ( ! $user) return;

        $user_data = $this->get_mapping_user_data($user);

        $user_roles = apply_filters('fusewp_user_sync_roles', ! empty($role) ? [$role] : $user->roles, $user_id, $action);

        // losing one role isn't leaving the site: "Any Roles" only unsubscribes a deleted user.
        if (self::SUBSCRIBE_ACTION == $action || empty($role)) $user_roles[] = 'any';

        $rule = fusewp_sync_get_rule_by_source($this->id);

        $destinations = fusewpVar($rule, 'destinations', [], true);

        if ( ! empty($destinations) && is_string($destinations)) {
            $destinations = json_decode($destinations, true);
        }

        if (is_array($destinations) && ! empty($destinations)) {

            // losing one role: keep the lists that a role the user still has (or "Any Roles") also syncs to.
            $kept_lists = [];

            if (self::UNSUBSCRIBE_ACTION == $action && ! empty($role)) {

                $remaining_roles = array_merge(array_diff((array)$user->roles, [$role]), ['any']);

                foreach ($destinations as $destination) {
                    if (in_array($destination['destination_item'] ?? '', $remaining_roles, true)) {
                        $kept_lists[] = $this->destination_list_key($destination);
                    }
                }
            }

            foreach ($destinations as $destination) {

                if (empty($destination['destination_item']) || ! in_array($destination['destination_item'], $user_roles)) continue;

                if ($kept_lists && in_array($this->destination_list_key($destination), $kept_lists, true)) continue;

                $integration = fusewpVar($destination, 'integration', '', true);

                if ( ! empty($integration)) {

                    $integration = fusewp_get_registered_sync_integrations($integration);

                    if (is_object($integration) && method_exists($integration, 'get_sync_action')) {

                        $sync_action = $integration->get_sync_action();

                        if ($integration instanceof IntegrationInterface) {

                            $list_id = fusewpVar($destination, $sync_action::EMAIL_LIST_FIELD_ID, '');

                            $email_address = $user_data->get('user_email');

                            if ($action == self::UNSUBSCRIBE_ACTION) {

                                QueueManager::push([
                                    'action'                => 'unsubscribe_user',
                                    'source_id'             => $this->id,
                                    'rule_id'               => $rule['id'],
                                    'destination'           => $destination,
                                    'integration'           => $sync_action->get_integration_id(),
                                    'mappingUserDataEntity' => $user_data,
                                    'extras'                => $user,
                                    'list_id'               => $list_id,
                                    'email_address'         => $email_address,
                                    'old_email_address'     => $old_email_address
                                ]);

                            } else {

                                QueueManager::push([
                                    'action'                => 'subscribe_user',
                                    'source_id'             => $this->id,
                                    'rule_id'               => $rule['id'],
                                    'destination'           => $destination,
                                    'integration'           => $sync_action->get_integration_id(),
                                    'mappingUserDataEntity' => $user_data,
                                    'extras'                => $user,
                                    'list_id'               => $list_id,
                                    'email_address'         => $email_address,
                                    'old_email_address'     => $old_email_address
                                ], 5, 1);

                            }
                        }
                    }
                }
            }
        }
    }

    public function get_bulk_sync_data($source_item_id, $paged, $number)
    {
        return get_users(['fields' => 'ID', 'paged' => $paged, 'number' => $number]);
    }

    public function bulk_sync_handler($item)
    {
        $this->sync_user($item['r']);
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