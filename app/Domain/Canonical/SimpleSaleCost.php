<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * An additional cost of a simple sale, booked to an account ([ESB-058]).
 */
readonly class SimpleSaleCost implements JsonSerializable
{
    public function __construct(
        public ?int $id,
        public string $accountNumber,
        public ?string $accountName,
        public ?float $amount,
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
