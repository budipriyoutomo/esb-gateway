<?php

namespace App\Domain\Canonical;

/**
 * A simple manufacturing entry to create or replace ([ESB-056]), as
 * validated by SaveSimpleManufacturingRequest. `outputs` is the one product
 * an assembly makes, or the results of a disassembly; `materials` are sent
 * by an actual-costing assembly only. Whether the BOM, the stock and the
 * locations fit is the ERP's to judge.
 */
readonly class SimpleManufacturingDraft
{
    /**
     * @param  list<SimpleManufacturingDraftItem>  $outputs
     * @param  list<SimpleManufacturingDraftItem>  $materials
     */
    public function __construct(
        public SimpleManufacturingCosting $costing,
        public SimpleManufacturingType $type,
        public int $branchId,
        public int $originLocationId,
        public int $destinationLocationId,
        public string $date,
        public int $bomId,
        public int|float $qty,
        public ?string $notes,
        public array $outputs,
        public array $materials = [],
    ) {}

    public function takesMaterials(): bool
    {
        return $this->costing === SimpleManufacturingCosting::Actual && $this->type === SimpleManufacturingType::Assembly;
    }
}
