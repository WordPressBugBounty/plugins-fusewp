<?php

namespace FuseWP\Core\Integrations;

/**
 * A sync action that renames a contact on an email change and can find a contact by email. Before a rename, the
 * queue checks the new address isn't already a contact (SyncQueueHandler::rename_target_is_free()): renaming onto
 * someone else's contact, or later moving it away, would take over their record.
 */
interface EmailChangeLookupInterface
{
    /**
     * @param string $email_address
     * @param string $list_id the list the job syncs to, for integrations whose contacts are per list.
     *
     * @return string|int|bool the contact's id; false when no contact has this email; true when one has but it's the
     *                         user's own (eg. a WordPress plugin already moved their linked contact): not renamed
     *                         onto, nor marked. A sync action whose contacts are per list defines the constant
     *                         EMAIL_CHANGE_PER_LIST, so a rename in one list doesn't vouch for another.
     * @throws \Exception when the CRM couldn't be asked: a failed lookup must not read as "not there".
     */
    public function email_change_contact_id($email_address, $list_id);
}
