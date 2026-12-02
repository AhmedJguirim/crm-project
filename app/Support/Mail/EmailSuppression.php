<?php

namespace App\Support\Mail;

use App\Models\Contact;

/**
 * The single suppression check for contact mail (FEAT-175): answers whether an address is suppressed in an
 * organization and why. Today the only source is the contact's "Do not email" flag; bounces and complaints (M3) extend
 * this class. Soft-deleted and merged contacts still count: the person asked not to be mailed.
 */
final class EmailSuppression
{
    /**
     * The contact of the organization that carries this address and is marked "Do not email", or null. Takes an
     * explicit organization id so a queued delivery can call it without a current tenant.
     */
    public static function suppressingContact(int $organizationId, ?string $email): ?Contact
    {
        if (blank($email)) {
            return null;
        }

        return Contact::withTrashed()
            ->forOrganization($organizationId)
            ->where('email', mb_strtolower(trim($email)))
            ->where('do_not_email', true)
            ->first();
    }

    /**
     * Plain text for a notification body; contains an address, so never written to a log.
     */
    public static function refusalMessage(Contact $contact): string
    {
        return "{$contact->email} is marked \"Do not email\" on the contact {$contact->name}.";
    }
}
