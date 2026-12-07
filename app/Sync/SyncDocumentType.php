<?php

namespace App\Sync;

/**
 * Which kind of ESB transaction a stored copy is (TODO-sync-transaksi.md).
 *
 * A case is added here together with its SyncableDocument implementation in
 * SyncDocumentTypes. Purchase request is the first (Phase 2).
 */
enum SyncDocumentType: string
{
    case PurchaseRequest = 'purchase-request';

    public function label(): string
    {
        return match ($this) {
            self::PurchaseRequest => 'Purchase request',
        };
    }
}
