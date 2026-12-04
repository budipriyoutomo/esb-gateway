<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One simple manufacturing entry with its materials and results
 * ([ESB-054]). People are named by full name where the ERP gives one.
 * `stockUsed` is the stock check: null when it was not (or could not be)
 * read.
 */
readonly class SimpleManufacturing implements JsonSerializable
{
    /**
     * @param  list<SimpleManufacturingItem>  $materials
     * @param  list<SimpleManufacturingItem>  $results
     */
    public function __construct(
        public string $provider,
        public string $number,
        public ?string $date,
        public ?string $notes,
        public ?int $typeId,
        public ?string $typeName,
        public ?int $bomId,
        public ?string $bomCode,
        public ?string $bomName,
        public ?string $productCode,
        public ?string $productName,
        public ?string $uomName,
        public ?float $qty,
        public ?int $branchId,
        public ?string $branchName,
        public ?int $originLocationId,
        public ?string $originLocationName,
        public ?int $destinationLocationId,
        public ?string $destinationLocationName,
        public ?int $statusId,
        public ?string $statusName,
        public array $materials = [],
        public array $results = [],
        public ?bool $stockUsed = null,
        public ?string $createdBy = null,
        public ?string $createdAt = null,
        public ?string $editedBy = null,
        public ?string $editedAt = null,
        public ?string $authorizedBy = null,
        public ?string $authorizedAt = null,
    ) {}

    public function type(): ?SimpleManufacturingType
    {
        return $this->typeId === null ? null : SimpleManufacturingType::tryFrom($this->typeId);
    }

    public function withStockUsed(?bool $stockUsed): self
    {
        $values = get_object_vars($this);
        $values['stockUsed'] = $stockUsed;

        return new self(...$values);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
