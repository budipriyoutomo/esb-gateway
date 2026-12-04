<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One row of the simple sales list ([ESB-058]). The total is the ERP's.
 */
readonly class SimpleSaleSummary implements JsonSerializable
{
    public function __construct(
        public string $provider,
        public string $number,
        public ?string $date,
        public ?int $branchId,
        public ?string $branchName,
        public ?int $customerId,
        public ?string $customerName,
        public ?int $paymentId,
        public ?string $paymentName,
        public ?string $currencySign,
        public ?float $total,
        public ?string $vatInvoiceNumber,
        public ?int $statusId,
        public ?string $statusName,
        public ?string $notes,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
