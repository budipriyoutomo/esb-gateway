<?php

namespace App\Domain\Canonical;

/**
 * One item of a SimpleSaleDraft. $id is the ERP's row it replaces, if any.
 * No total or tax amount: the ERP computes them from the tax id.
 */
readonly class SimpleSaleDraftLine
{
    public function __construct(
        public ?int $id,
        public int $productDetailId,
        public int|float $qty,
        public int|float $price,
        public int|float|null $discount = null,
        public int|float|null $discountPercent = null,
        public ?int $taxId = null,
        public bool $luxury = false,
        public ?string $notes = null,
    ) {}
}
