<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One row of the receipt list ([ESB-062]). The vendor's row carries names,
 * not ids, for the branch and the customer. The total is the ERP's.
 */
readonly class ReceiptSummary implements JsonSerializable
{
    public function __construct(
        public string $provider,
        public string $number,
        public ?string $date,
        public ?string $branchName,
        public ?string $customerName,
        public ?string $paymentName,
        public ?float $total,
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
