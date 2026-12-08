<?php

namespace App\Sync\Types;

use App\Domain\Canonical\InventoryKind;
use App\Sync\ReferenceResolver;
use App\Sync\SyncableDocument;
use App\Sync\SyncDocumentType;
use App\Sync\Types\Concerns\RaisedFromReference;

/**
 * Goods receipts of goods deliveries and of purchase orders
 * (TODO-sync-transaksi.md Phases 5.2, 5.3): created on the target from the
 * delivery or order this sync sent there. A receipt is kept at its receiving
 * branch and location. The supplier's delivery note number (`deliveryNum`
 * on a purchase order receipt) is not carried.
 *
 * TBD (docs/esb/open-questions.md 3.2): the vendor does not document which
 * references a receipt takes, nor what a delivery's receipt names as its
 * transaction type. Any reference but a purchase order is taken to be a
 * goods delivery, and waits for a delivery of that number.
 */
final class GoodsReceiptSync implements SyncableDocument
{
    use RaisedFromReference;

    /**
     * Source status names that mean "authorized" (B4): 3 Authorized, and 5
     * Received, 8 Finished, 11 Invoice and 25 Closed, which a receipt reaches
     * only once authorized (InventoryKind::statuses()). 4 Receiving is not
     * known to follow an authorization.
     */
    private const AUTHORIZED_STATUS_NAMES = ['AUTHORIZED', 'RECEIVED', 'FINISHED', 'INVOICE', 'CLOSED'];

    public function type(): SyncDocumentType
    {
        return SyncDocumentType::GoodsReceipt;
    }

    private function kind(): InventoryKind
    {
        return InventoryKind::GoodsReceipts;
    }

    private function branchSide(): string
    {
        return 'to';
    }

    private function targetReference(?string $transactionType, string $reference, ReferenceResolver $references): string
    {
        if ($transactionType !== null && ReferenceResolver::normalise($transactionType) === 'PURCHASE ORDER') {
            return $references->sentDocument(SyncDocumentType::PurchaseOrder, $reference);
        }

        return $references->sentDocument(SyncDocumentType::GoodsDelivery, $reference);
    }

    private function quantityProblem(float $qty): ?string
    {
        return $qty <= 0 ? 'the quantity must be more than zero.' : null;
    }

    private function assetsReason(): string
    {
        return 'Asset receipts are not synced.';
    }

    private function sendsProduct(): bool
    {
        return true;
    }

    private function authorizedStatusNames(): array
    {
        return self::AUTHORIZED_STATUS_NAMES;
    }
}
