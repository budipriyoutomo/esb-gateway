<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One customer price (ESB Core GET /customer-pricelist/{id}, [ESB-070]).
 * The vendor's detail carries no id of its own: it is the one asked for.
 * The ERP keeps no active flag on it, so `active` is always null.
 */
readonly class CustomerPricelist implements JsonSerializable
{
    public function __construct(
        public string $provider,
        public int $id,
        public ?int $customerId,
        public ?string $customerName,
        public int $productDetailId,
        public ?string $productName,
        public ?string $unit,
        public ?int $currencyId,
        public ?string $currencyName,
        public ?float $price,
        public ?string $priceDate,
        public ?string $expireDate,
        public ?string $createdBy = null,
        public ?string $createdAt = null,
        public ?string $editedBy = null,
        public ?string $editedAt = null,
        public ?bool $active = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
