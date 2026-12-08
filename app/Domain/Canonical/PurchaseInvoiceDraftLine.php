<?php

namespace App\Domain\Canonical;

/**
 * One line of a PurchaseInvoiceDraft. `referenceNumber` is the goods receipt
 * (or purchase order) the line is invoiced from, on the provider the invoice
 * is created on. `qty` is the invoiced and `qtyGoods` the received quantity.
 * `taxId` is an extra tax on that provider. The tax figures carry the
 * vendor's own names (see PurchaseInvoiceLine).
 * Null is "not given".
 */
readonly class PurchaseInvoiceDraftLine
{
    public function __construct(
        public string $referenceNumber,
        public int $productDetailId,
        public int|float $qty,
        public int|float $qtyGoods,
        public int|float $price,
        public int|float $discount = 0,
        public int|float $discountPercent = 0,
        public ?int $taxId = null,
        public int|float|null $taxRate = null,
        public int|float|null $vatValue = null,
        public int|float|null $vatTotal = null,
        public bool $luxuryItem = false,
        public int|float|null $poPrice = null,
        public int|float|null $poDiscount = null,
    ) {}
}
