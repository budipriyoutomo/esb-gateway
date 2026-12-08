<?php

namespace App\Sync\Types;

use App\Domain\Canonical\InventoryKind;
use App\Sync\ReferenceResolver;
use App\Sync\SyncableDocument;
use App\Sync\SyncDocumentType;
use App\Sync\Types\Concerns\RaisedFromReference;
use App\Sync\UnresolvedReference;

/**
 * Goods deliveries of transfer requests (TODO-sync-transaksi.md Phase 5.2):
 * created on the target from the transfer request this sync sent there. A
 * delivery is kept at its origin branch and location. Deliveries of anything
 * else (a sales order) are not synced.
 */
final class GoodsDeliverySync implements SyncableDocument
{
    use RaisedFromReference;

    /**
     * Source status names that mean "authorized" (B4): 3 Authorized, and 8
     * Finished, which a delivery reaches only once authorized
     * (InventoryKind::statuses()). 27 Released is not known to follow an
     * authorization, so it leaves the target's copy a draft.
     */
    private const AUTHORIZED_STATUS_NAMES = ['AUTHORIZED', 'FINISHED'];

    public function type(): SyncDocumentType
    {
        return SyncDocumentType::GoodsDelivery;
    }

    private function kind(): InventoryKind
    {
        return InventoryKind::GoodsDeliveries;
    }

    private function branchSide(): string
    {
        return 'from';
    }

    /**
     * The vendor names a transfer request reference "Transfer Request"
     * (transType); a delivery that names none is taken to be one, and
     * waits for a transfer request of that number.
     */
    private function targetReference(?string $transactionType, string $reference, ReferenceResolver $references): string
    {
        if ($transactionType !== null && ReferenceResolver::normalise($transactionType) !== 'TRANSFER REQUEST') {
            throw new UnresolvedReference(sprintf('It delivers %s %s: only deliveries of transfer requests are synced.', $transactionType, $reference));
        }

        return $references->sentDocument(SyncDocumentType::GoodsTransferRequest, $reference);
    }

    /** The vendor's minimum is 0. */
    private function quantityProblem(float $qty): ?string
    {
        return $qty < 0 ? 'the quantity cannot be below zero.' : null;
    }

    private function assetsReason(): string
    {
        return 'Asset deliveries are not synced.';
    }

    private function sendsProduct(): bool
    {
        return false;
    }

    private function authorizedStatusNames(): array
    {
        return self::AUTHORIZED_STATUS_NAMES;
    }
}
