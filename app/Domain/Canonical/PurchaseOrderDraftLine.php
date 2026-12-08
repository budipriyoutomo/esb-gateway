<?php

namespace App\Domain\Canonical;

/**
 * One product line of a PurchaseOrderDraft. `discount` is an amount and
 * `discountPercent` a percentage; `vat` says whether VAT applies, and
 * `vatValue` / `dppValue` are the VAT and its tax base as the order has
 * them. Null is "not given".
 */
readonly class PurchaseOrderDraftLine
{
    public function __construct(
        public int $productDetailId,
        public int|float $qty,
        public int|float $price,
        public int|float $discount = 0,
        public int|float $discountPercent = 0,
        public bool $vat = false,
        public int|float|null $vatValue = null,
        public int|float|null $dppValue = null,
        public ?string $notes = null,
    ) {}
}
