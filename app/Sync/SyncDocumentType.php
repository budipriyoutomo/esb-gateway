<?php

namespace App\Sync;

/**
 * Which kind of ESB transaction a stored copy is (TODO-sync-transaksi.md).
 *
 * A case is added here together with its SyncableDocument implementation in
 * SyncDocumentTypes. Purchase request is the first (Phase 2), memorial
 * journal the second, disbursement the third (B2, Phase 5.1), goods transfer
 * request the fourth, item journal the fifth and simple transfer the sixth
 * (Phase 5.1). Goods delivery and goods receipt are raised from another
 * document (Phase 5.2). Purchase order, purchase invoice and simple purchase
 * are Phase 5.3.
 */
enum SyncDocumentType: string
{
    case PurchaseRequest = 'purchase-request';

    case MemorialJournal = 'memorial-journal';

    case Disbursement = 'disbursement';

    case GoodsTransferRequest = 'goods-transfer-request';

    case ItemJournal = 'item-journal';

    case SimpleTransfer = 'simple-transfer';

    case GoodsDelivery = 'goods-delivery';

    case GoodsReceipt = 'goods-receipt';

    case PurchaseOrder = 'purchase-order';

    case PurchaseInvoice = 'purchase-invoice';

    case SimplePurchase = 'simple-purchase';

    public function label(): string
    {
        return match ($this) {
            self::PurchaseRequest => 'Purchase request',
            self::MemorialJournal => 'Memorial journal',
            self::Disbursement => 'Disbursement',
            self::GoodsTransferRequest => 'Goods transfer request',
            self::ItemJournal => 'Item journal',
            self::SimpleTransfer => 'Simple transfer',
            self::GoodsDelivery => 'Goods delivery',
            self::GoodsReceipt => 'Goods receipt',
            self::PurchaseOrder => 'Purchase order',
            self::PurchaseInvoice => 'Purchase invoice',
            self::SimplePurchase => 'Simple purchase',
        };
    }

    /**
     * Whether a pull can be narrowed to branches. A memorial journal has no
     * branch of its own -- each line has one -- and its list takes no
     * branch filter. A simple transfer's list takes none either, but its
     * rows name the origin branch, so a pull keeps them by that name.
     */
    public function filtersByBranch(): bool
    {
        return $this !== self::MemorialJournal;
    }
}
