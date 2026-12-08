<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * Where a customer's tax invoices are addressed ([ESB-074]). With
 * `referMain` the ERP uses the customer's own address and the rest is unused.
 */
readonly class CustomerTaxAddress implements JsonSerializable
{
    public function __construct(
        public bool $referMain,
        public ?string $address = null,
        public ?string $block = null,
        public ?string $number = null,
        public ?string $rt = null,
        public ?string $rw = null,
        public ?string $subDistrict = null,
        public ?string $district = null,
        public ?string $city = null,
        public ?string $state = null,
        public ?string $country = null,
        public ?string $zipCode = null,
        public ?string $phone = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
