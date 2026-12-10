<?php

namespace App\Integrations\ESB;

/**
 * A contact email as the ERP takes it.
 *
 * The ERP's validator refuses what FILTER_VALIDATE_EMAIL refuses (no domain
 * dot, spaces, several addresses) -- and refuses "_@_._" too, its own value
 * for a contact without an email: its GET returns it, its app does not
 * require an email. So "_@_._" is accepted where an email is checked, kept
 * as read in payloads and comparisons, and sent as no email (2026-12-10).
 */
final class ContactEmail
{
    public const ERP_NO_EMAIL = '_@_._';

    public static function accepted(mixed $email): bool
    {
        if ($email === null || (is_string($email) && trim($email) === '')) {
            return true;
        }

        if ($email === self::ERP_NO_EMAIL) {
            return true;
        }

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * The email to put in a request body: none for the ERP's no-email value.
     */
    public static function forRequest(?string $email): ?string
    {
        return $email === null || trim($email) === self::ERP_NO_EMAIL ? null : $email;
    }
}
