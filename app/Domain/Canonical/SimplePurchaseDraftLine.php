<?php

namespace App\Domain\Canonical;

/**
 * One product line of a SimplePurchaseDraft. `taxId` is a tax on the
 * provider the purchase is created on; the tax figures carry the vendor's own
 * names (see SimplePurchaseLine). Null is "not given".
 */
readonly class SimplePurchaseDraftLine
{
    public function __construct(
        public int $productDetailId,
        public int|float $qty,
        public int|float $price,
        public int|float $discount = 0,
        public int|float $discountPercent = 0,
        public ?int $taxId = null,
        public int|float|null $taxRate = null,
        public int|float|null $vat = null,
        public int|float|null $vatValue = null,
        public int|float|null $dppValue = null,
        public bool $luxuryItem = false,
        public int|float|null $pricelistPrice = null,
        public ?string $notes = null,
    ) {}
}
