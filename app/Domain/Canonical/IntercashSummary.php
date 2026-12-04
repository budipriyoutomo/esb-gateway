<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One row of the intercash list ([ESB-066]): money moved from one cash /
 * bank account to another. The total is in the source currency, as the ERP
 * sends it.
 */
readonly class IntercashSummary implements JsonSerializable
{
    public function __construct(
        public string $provider,
        public string $number,
        public ?string $date,
        public ?int $sourceBranchId,
        public ?string $sourceBranchName,
        public ?string $sourceAccountNumber,
        public ?int $destinationBranchId,
        public ?string $destinationBranchName,
        public ?string $destinationAccountNumber,
        public ?float $sourceTotal,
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
