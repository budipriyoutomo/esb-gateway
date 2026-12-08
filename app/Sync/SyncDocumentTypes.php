<?php

namespace App\Sync;

use App\Sync\Types\DisbursementSync;
use App\Sync\Types\GoodsDeliverySync;
use App\Sync\Types\GoodsReceiptSync;
use App\Sync\Types\GoodsTransferRequestSync;
use App\Sync\Types\ItemJournalSync;
use App\Sync\Types\MemorialJournalSync;
use App\Sync\Types\PurchaseInvoiceSync;
use App\Sync\Types\PurchaseOrderSync;
use App\Sync\Types\PurchaseRequestSync;
use App\Sync\Types\SimplePurchaseSync;
use App\Sync\Types\SimpleTransferSync;
use Illuminate\Contracts\Container\Container;

/**
 * The SyncableDocument for each SyncDocumentType.
 */
final class SyncDocumentTypes
{
    public function __construct(private readonly Container $container) {}

    public function for(SyncDocumentType $type): SyncableDocument
    {
        return $this->container->make(match ($type) {
            SyncDocumentType::PurchaseRequest => PurchaseRequestSync::class,
            SyncDocumentType::MemorialJournal => MemorialJournalSync::class,
            SyncDocumentType::Disbursement => DisbursementSync::class,
            SyncDocumentType::GoodsTransferRequest => GoodsTransferRequestSync::class,
            SyncDocumentType::ItemJournal => ItemJournalSync::class,
            SyncDocumentType::SimpleTransfer => SimpleTransferSync::class,
            SyncDocumentType::GoodsDelivery => GoodsDeliverySync::class,
            SyncDocumentType::GoodsReceipt => GoodsReceiptSync::class,
            SyncDocumentType::PurchaseOrder => PurchaseOrderSync::class,
            SyncDocumentType::PurchaseInvoice => PurchaseInvoiceSync::class,
            SyncDocumentType::SimplePurchase => SimplePurchaseSync::class,
        });
    }

    /**
     * @return list<array{value: string, label: string, filtersByBranch: bool}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (SyncDocumentType $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
                // Whether the pull form offers a branch picker for this type.
                'filtersByBranch' => $type->filtersByBranch(),
            ],
            SyncDocumentType::cases(),
        );
    }
}
