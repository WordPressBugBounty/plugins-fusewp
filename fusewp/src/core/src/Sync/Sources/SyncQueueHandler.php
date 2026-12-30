<?php

namespace FuseWP\Core\Sync\Sources;

use FuseWP\Core\Integrations\EmailChangeLookupInterface;

class SyncQueueHandler
{
    public function __construct()
    {
        add_action('fusewp_queued_job_handler', [$this, 'handler'], 20);
    }

    /**
     * @throws \Exception
     */
    public function handler($item)
    {
        if (isset($item['action']) && in_array($item['action'], ['subscribe_user', 'unsubscribe_user'])) {

            // eg. the opt-in checkbox stops a subscribe for a contact who did not consent.
            if ( ! apply_filters('fusewp_sync_queue_should_process', true, $item)) return;

            $integration = fusewp_get_registered_sync_integrations($item['integration']);

            if ( ! is_object($integration)) return;

            $sync_action = $integration->get_sync_action();
            $list_id     = $item['list_id'];

            $GLOBALS['fusewp_sync_source_id']             = $item['source_id'];
            $GLOBALS['fusewp_sync_destination'][$list_id] = $item['destination'];
            $GLOBALS['fusewp_sync_execution_rule_id']     = $item['rule_id'];
            $GLOBALS['fusewp_sync_destination_extras']    = $item['extras'];

            $args = [$item['list_id'], $item['email_address']];

            if ($item['action'] == 'subscribe_user') {
                $args[] = $item['mappingUserDataEntity'];
                $args[] = AbstractSyncSource::filter_out_fusewpEmail_from_custom_fields_array(
                    fusewpVar($item['destination'], $sync_action::CUSTOM_FIELDS_FIELD_ID, [])
                );
                $args[] = fusewpVar($item['destination'], $sync_action::TAGS_FIELD_ID, '');
                $args[] = self::rename_target_is_free($item, $sync_action, self::old_email_to_send($item));

                // a rename about to run, past the checks: a later chain may rename on from its new address (via_with_contact()).
                if ('' !== $args[5] && $sync_action instanceof EmailChangeLookupInterface) set_transient(self::tried_key($item, $args[5], $sync_action), 1, DAY_IN_SECONDS);
            }

            if (defined('FUSEWP_BULK_SYNC_PROCESS_TASK')) {

                $cache_expiration = apply_filters('fusewp_bulk_sync_processed_cache_expiration', DAY_IN_SECONDS);

                $cache_key = hash("sha256", serialize($item));

                // one transient a record (not one option rewritten for every record, several MB on a big site).
                $processed = fusewp_bulk_sync_processed_key($cache_key);

                // an expiration of 0 turns skipping off (a transient without one would never expire).
                $is_bulk_sync_cache_enabled = apply_filters('fusewp_bulk_sync_cache_enabled', true) && $cache_expiration > 0;

                if ($is_bulk_sync_cache_enabled && get_transient($processed)) return;

                $is_success = call_user_func_array([$sync_action, $item['action']], $args);

                if ($is_success) self::remember_rename($item, $args);

                if ($is_bulk_sync_cache_enabled && $is_success) set_transient($processed, 1, $cache_expiration);

            } else {

                $is_success = call_user_func_array([$sync_action, $item['action']], $args);

                if (false === $is_success) {
                    // throw exception so it can be retried later
                    throw new \Exception('Sync Error. We will retry later');
                }

                self::remember_rename($item, $args);

                if ('unsubscribe_user' === $item['action']) fusewp_warn_if_list_gone($integration, $list_id);
            }
        }
    }

    public static function get_instance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new self();
        }

        return $instance;
    }

    /**
     * An email change: several jobs (one per source syncing the user to a list) carry the old email. The first to run
     * renames the contact; after that the contact is under the new email, and renaming again would look for the old
     * one and miss, so later jobs subscribe by the new email. A rename job that fails or is skipped leaves the next
     * job to do it.
     */
    protected static function rename_key($item)
    {
        return 'fusewp_renamed_' . md5(implode('|', [
                $item['integration'] ?? '',
                $item['list_id'] ?? '',
                strtolower((string)($item['old_email_address'] ?? '')),
                strtolower((string)($item['email_address'] ?? ''))
            ]));
    }

    /**
     * The old address to send with a subscribe: '' when there's none, it's the same, or the rename was done.
     */
    public static function old_email_to_send($item)
    {
        $old = (string)($item['old_email_address'] ?? '');

        if ('' === $old || 0 === strcasecmp($old, (string)($item['email_address'] ?? '')) || get_transient(self::rename_key($item))) {
            return '';
        }

        // the old address belonged to another contact in this integration (see fusewp_mark_email_not_owned()):
        // renaming would move that person's contact to this user's new address. Sync the new address as its own.
        if (fusewp_is_email_not_owned($item['integration'] ?? '', $old)) return '';

        /**
         * Whether an email change updates the existing contact (true) or syncs the new address as its own (false).
         *
         * @param bool $update
         * @param array $item the queued job
         */
        if ( ! apply_filters('fusewp_sync_update_contact_on_email_change', true, $item)) return '';

        return $old;
    }

    /**
     * Before a rename, for integrations that can look contacts up: when the new address already is a contact, it isn't
     * renamed onto. That contact is updated as any sync of it would be, and its address marked as not the user's
     * (fusewp_mark_email_not_owned()), so a later change away from it can't move it either. Not when this same change
     * renamed it (another list's job, or a retry). Kept out of old_email_to_send(), which the queue's dedupe also calls.
     *
     * @throws \Exception when the lookup fails: the job is retried.
     */
    protected static function rename_target_is_free($item, $sync_action, $old)
    {
        if ( ! $sync_action instanceof EmailChangeLookupInterface) return $old;

        // a chain merged by the queue back to its first address (a → b → a): nothing to rename unless the contact
        // already moved to b (that job renamed, then failed on a later step).
        if ('' === $old) {
            $back = ! empty($item['email_change_via']) && 0 === strcasecmp((string)($item['old_email_address'] ?? ''), (string)$item['email_address'])
                    && apply_filters('fusewp_sync_update_contact_on_email_change', true, $item);

            return $back && ! $sync_action->email_change_contact_id($item['email_address'], $item['list_id']) ? self::via_with_contact($item, $sync_action) : '';
        }

        $found = $sync_action->email_change_contact_id($item['email_address'], $item['list_id']);

        if ( ! $found) {
            // a chain merged by the queue (a → b → c, see Connection::merge_chained_email_changes()): when there's no
            // contact under a any more, rename from the newest in-between address that has one.
            if ( ! empty($item['email_change_via']) && ! $sync_action->email_change_contact_id($old, $item['list_id'])) {
                return self::via_with_contact($item, $sync_action) ?: $old;
            }

            return $old;
        }

        if (true !== $found && ! self::change_recorded($item, defined(get_class($sync_action) . '::EMAIL_CHANGE_PER_LIST'))) {
            fusewp_mark_email_not_owned($item['integration'], $item['email_address']);
        }

        return '';
    }

    /**
     * The newest in-between address of a merged chain that has a contact (and may be renamed), or ''. Only an address
     * a rename of this chain moved the contact to: one the merge skipped (a → b dropped before it ran) was never
     * checked, and its contact may be another person's (b's own), which renaming on would take over.
     */
    protected static function via_with_contact($item, $sync_action)
    {
        $chain = array_merge([(string)($item['old_email_address'] ?? '')], (array)($item['email_change_via'] ?? []));

        for ($i = count($chain) - 1; $i > 0; $i--) {

            $via     = $chain[$i];
            $reached = false;

            foreach (array_slice($chain, 0, $i) as $from) {
                if ($reached = (bool)get_transient(self::tried_key(['email_address' => $via] + $item, $from, $sync_action))) break;
            }

            if ( ! $reached || fusewp_is_email_not_owned($item['integration'], $via)) continue;

            if ($sync_action->email_change_contact_id($via, $item['list_id'])) return $via;
        }

        return '';
    }

    /**
     * Set when a rename from $from to the job's new address is about to run: past rename_target_is_free(), so the
     * new address was checked. Per list where the integration's contacts are (EMAIL_CHANGE_PER_LIST).
     */
    protected static function tried_key($item, $from, $sync_action)
    {
        return 'fusewp_rename_tried_' . md5(implode('|', [
                $item['integration'] ?? '',
                defined(get_class($sync_action) . '::EMAIL_CHANGE_PER_LIST') ? (string)($item['list_id'] ?? '') : '',
                strtolower(trim((string)$from)),
                strtolower(trim((string)($item['email_address'] ?? '')))
            ]));
    }

    /**
     * Whether a rename to the job's new address was done in this change: from its old address, or from any in-between
     * address of a chain the queue merged (another list's jobs may have taken those steps).
     */
    protected static function change_recorded($item, $per_list)
    {
        foreach (array_merge([$item['old_email_address'] ?? ''], (array)($item['email_change_via'] ?? [])) as $from) {
            if (get_transient(self::change_key(['old_email_address' => $from] + $item, $per_list))) return true;
        }

        return false;
    }

    /**
     * Whether a queued rename was already done in its integration (another list's job for that change).
     *
     * @param array $item the queued job
     */
    public static function email_change_done($item)
    {
        try {
            $sync_action = fusewp_get_registered_sync_integrations($item['integration'] ?? '')->get_sync_action();
        } catch (\Throwable $e) {
            return false;
        }

        return self::change_recorded($item, defined(get_class($sync_action) . '::EMAIL_CHANGE_PER_LIST'));
    }

    /**
     * Set once a rename worked: for the integration as a whole (rename_key() is per list), or per list where its
     * contacts are (EMAIL_CHANGE_PER_LIST), so a rename in one list doesn't exempt another list's contact.
     */
    protected static function change_key($item, $per_list = false)
    {
        return 'fusewp_email_changed_' . md5(implode('|', [
                $item['integration'] ?? '',
                $per_list ? (string)($item['list_id'] ?? '') : '',
                strtolower((string)($item['old_email_address'] ?? '')),
                strtolower((string)($item['email_address'] ?? ''))
            ]));
    }

    protected static function remember_rename($item, $args)
    {
        if ('subscribe_user' !== ($item['action'] ?? '') || empty($args[5])) return;

        // the change as queued, and the rename that ran when it was from an in-between address (a merged chain).
        foreach (array_unique([strtolower((string)$item['old_email_address']), strtolower((string)$args[5])]) as $from) {

            $done = ['old_email_address' => $from] + $item;

            set_transient(self::rename_key($done), 1, DAY_IN_SECONDS);
            foreach ([false, true] as $per_list) set_transient(self::change_key($done, $per_list), 1, DAY_IN_SECONDS);

            // a change back (new to old) later is a rename again, and isn't vouched for by this one.
            $back = ['old_email_address' => $item['email_address'] ?? '', 'email_address' => $from] + $item;
            delete_transient(self::rename_key($back));
            foreach ([false, true] as $per_list) delete_transient(self::change_key($back, $per_list));
        }
    }

}