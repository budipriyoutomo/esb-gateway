<?php

namespace App\Actions\SimpleSales;

use App\Actions\Support\ApprovableDocument;
use App\Audit\AuditAction;

/**
 * How a simple sale's writes are locked and audited (see DocumentWrites).
 * One lock per sale covers every write to it: decisions, delete, update.
 */
final class SimpleSales
{
    public static function approvable(): ApprovableDocument
    {
        return new ApprovableDocument(
            lockPrefix: 'simple-sale',
            authorized: AuditAction::SimpleSaleAuthorized,
            rejected: AuditAction::SimpleSaleRejected,
            deleted: AuditAction::SimpleSaleDeleted,
            writeUnconfirmed: AuditAction::SimpleSaleWriteUnconfirmed,
        );
    }
}
