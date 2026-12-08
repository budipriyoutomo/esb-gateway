<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One customer price for one product unit (ESB Core GET /customer-pricelist,
 * [ESB-070]). Display only: the ERP is the authority on prices.
 */
readonly class CustomerPricelistEntry implements JsonSerializable
{
    public function __construct(
        public string $provider,
        /** Opens GET /customer-pricelist/{id}. */
        public ?int $id,
        public ?string $customerName,
        public ?string $productCode,
        public ?string $productName,
        public ?string $unit,
        public ?string $currencyName,
        public ?float $price,
        public ?string $priceDate,
        public ?string $expireDate,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
