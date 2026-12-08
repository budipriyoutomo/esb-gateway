<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One customer as the ERP's list shows it (ESB Core GET /customer, [ESB-074]).
 */
readonly class CustomerSummary implements JsonSerializable
{
    public function __construct(
        public string $provider,
        public ?int $id,
        public ?string $code,
        public string $name,
        public ?string $categoryName,
        public ?string $address,
        public ?string $picName,
        public ?string $picPhone,
        public ?int $paymentDueDays,
        public ?bool $active,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
