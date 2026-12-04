<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One item of a simple sale ([ESB-058]): a product in a unit (its product
 * detail). Prices, discounts, taxes and totals are the ERP's figures, shown
 * as sent.
 */
readonly class SimpleSaleLine implements JsonSerializable
{
    public function __construct(
        public ?int $id,
        public ?int $productDetailId,
        public ?string $productCode,
        public ?string $productName,
        public ?string $uomName,
        public ?float $qty,
        public ?float $price,
        public ?float $discount,
        public ?float $discountPercent,
        public ?int $taxId,
        public ?string $taxName,
        public ?float $taxRate,
        public ?float $vatAmount,
        public ?float $total,
        public ?bool $luxury,
        public ?string $notes,
        public ?float $stock = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
