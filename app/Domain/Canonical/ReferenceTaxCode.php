<?php

namespace App\Domain\Canonical;

/**
 * One reference tax code a unit of measure points at (ESB Core GET
 * /common/reftax): the tax authority's unit code, e.g. "KGM - Kilogram". Not a
 * tax rate.
 */
readonly class ReferenceTaxCode
{
    public function __construct(
        public int $id,
        public ?string $code,
        public string $name,
    ) {}
}
