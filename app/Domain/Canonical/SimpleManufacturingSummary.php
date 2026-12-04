<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One row of the simple manufacturing list ([ESB-054]).
 */
readonly class SimpleManufacturingSummary implements JsonSerializable
{
    public function __construct(
        public string $provider,
        public string $number,
        public ?string $date,
        public ?int $bomId,
        public ?string $bomCode,
        public ?string $bomName,
        public ?int $typeId,
        public ?string $typeName,
        public ?int $branchId,
        public ?string $branchName,
        public ?float $qty,
        public ?int $statusId,
        public ?string $statusName,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
