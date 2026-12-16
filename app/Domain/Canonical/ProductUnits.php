<?php

namespace App\Domain\Canonical;

/**
 * One product and its active units, as GET /product/{productID} returns it
 * ([ESB-016], ADR-023). Each unit is a product detail a template line can
 * point at.
 *
 * Inactive units are kept apart: pickers and imports offer only active ones,
 * but a sync must still match a unit that is inactive in both companies and
 * still on open documents (production, 2026-12-16).
 */
readonly class ProductUnits
{
    /**
     * @param  list<ProductDetailOption>  $units  Active units only.
     * @param  list<ProductDetailOption>  $inactiveUnits  The rest, for the sync only.
     */
    public function __construct(
        public int $productId,
        public ?string $productCode,
        public string $productName,
        public ?bool $active,
        public array $units,
        public array $inactiveUnits = [],
    ) {}
}
