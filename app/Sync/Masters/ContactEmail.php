<?php

namespace App\Sync\Masters;

/**
 * Whether a contact email can be sent to the ERP as it is.
 *
 * The ERP's validator refuses what FILTER_VALIDATE_EMAIL refuses (no domain
 * dot, spaces, several addresses). "_@_._" is the ERP's own value for a
 * contact without an email: its GET returns it and its app does not require
 * an email, so it is copied back as read (2026-12-10, owner's decision).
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
}
