<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * A customer's bank account ([ESB-074]). The id is null for one not saved yet.
 */
readonly class CustomerBankAccount implements JsonSerializable
{
    public function __construct(
        public ?int $id,
        public ?string $bankName,
        public ?string $accountName,
        public ?string $accountNumber,
        public bool $active,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
