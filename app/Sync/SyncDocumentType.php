<?php

namespace App\Sync;

/**
 * Which kind of ESB transaction a stored copy is (TODO-sync-transaksi.md).
 *
 * A case is added here together with its SyncableDocument implementation in
 * SyncDocumentTypes. Purchase request is the first (Phase 2), memorial
 * journal the second and disbursement the third (B2, Phase 5.1).
 */
enum SyncDocumentType: string
{
    case PurchaseRequest = 'purchase-request';

    case MemorialJournal = 'memorial-journal';

    case Disbursement = 'disbursement';

    public function label(): string
    {
        return match ($this) {
            self::PurchaseRequest => 'Purchase request',
            self::MemorialJournal => 'Memorial journal',
            self::Disbursement => 'Disbursement',
        };
    }

    /**
     * Whether a pull can be narrowed to branches. A memorial journal has no
     * branch of its own -- each line has one -- and its list takes no
     * branch filter.
     */
    public function filtersByBranch(): bool
    {
        return $this !== self::MemorialJournal;
    }
}
