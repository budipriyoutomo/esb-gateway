<?php

namespace App\Actions\Receipts;

use App\Actions\Support\ApprovableDocument;
use App\Audit\AuditAction;

/**
 * How a receipt's writes are locked and audited (see DocumentWrites). One
 * lock per receipt covers every write to it: decisions, delete, update.
 */
final class Receipts
{
    public static function approvable(): ApprovableDocument
    {
        return new ApprovableDocument(
            lockPrefix: 'receipt',
            authorized: AuditAction::ReceiptAuthorized,
            rejected: AuditAction::ReceiptRejected,
            deleted: AuditAction::ReceiptDeleted,
            writeUnconfirmed: AuditAction::ReceiptWriteUnconfirmed,
        );
    }
}
