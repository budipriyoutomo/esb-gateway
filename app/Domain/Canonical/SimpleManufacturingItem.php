<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One material used, or one result made, by a simple manufacturing entry
 * ([ESB-054]): a product in a unit (its product detail). Quantities and HPP
 * are the ERP's figures, shown as sent. Fields a list does not carry are
 * null (materials have no expiry or weight factor; results no stock).
 */
readonly class SimpleManufacturingItem implements JsonSerializable
{
    public function __construct(
        public ?int $id,
        public ?int $productDetailId,
        public ?string $productCode,
        public ?string $productName,
        public ?string $uomName,
        public ?float $formulaQty = null,
        public ?float $qty = null,
        public ?float $stockQty = null,
        public ?float $hpp = null,
        public ?string $expiredDate = null,
        public ?float $weightFactor = null,
        public ?float $actualTotalQty = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
