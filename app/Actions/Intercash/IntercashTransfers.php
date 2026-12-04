<?php

namespace App\Actions\Intercash;

use App\Actions\Support\ApprovableDocument;
use App\Audit\AuditAction;

/**
 * How an intercash transfer's writes are locked and audited (see
 * DocumentWrites). One lock per transfer covers every write to it.
 */
final class IntercashTransfers
{
    public static function approvable(): ApprovableDocument
    {
        return new ApprovableDocument(
            lockPrefix: 'intercash',
            authorized: AuditAction::IntercashAuthorized,
            rejected: AuditAction::IntercashRejected,
            deleted: AuditAction::IntercashDeleted,
            writeUnconfirmed: AuditAction::IntercashWriteUnconfirmed,
        );
    }
}
