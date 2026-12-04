<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One account line of a receipt ([ESB-062]). The vendor names the branch by
 * id only. The amount is as sent.
 */
readonly class ReceiptLine implements JsonSerializable
{
    public function __construct(
        public ?int $branchId,
        public string $accountNumber,
        public ?string $accountName,
        public ?string $description,
        public ?float $amount,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
