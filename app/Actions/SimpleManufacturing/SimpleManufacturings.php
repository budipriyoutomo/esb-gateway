<?php

namespace App\Actions\SimpleManufacturing;

use App\Actions\Support\ApprovableDocument;
use App\Audit\AuditAction;

/**
 * How a simple manufacturing entry's writes are locked and audited (see
 * DocumentWrites). One lock per entry covers every write to it: decisions,
 * delete, update.
 */
final class SimpleManufacturings
{
    public static function approvable(): ApprovableDocument
    {
        return new ApprovableDocument(
            lockPrefix: 'simple-manufacturing',
            authorized: AuditAction::SimpleManufacturingAuthorized,
            rejected: AuditAction::SimpleManufacturingRejected,
            deleted: AuditAction::SimpleManufacturingDeleted,
            writeUnconfirmed: AuditAction::SimpleManufacturingWriteUnconfirmed,
        );
    }
}
