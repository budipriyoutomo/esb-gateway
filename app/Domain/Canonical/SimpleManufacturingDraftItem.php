<?php

namespace App\Domain\Canonical;

/**
 * One material or one result of a SimpleManufacturingDraft. $id is the
 * ERP's row it replaces, if any. What $qty means depends on the variant
 * ([ESB-056]): the result qty of an actual assembly, the total qty of an
 * actual material or disassembly result; unused otherwise.
 */
readonly class SimpleManufacturingDraftItem
{
    public function __construct(
        public ?int $id,
        public int $productDetailId,
        public int|float|null $qty = null,
        public ?string $expiredDate = null,
        public int|float|null $weightFactor = null,
    ) {}
}
