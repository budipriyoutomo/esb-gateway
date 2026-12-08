<?php

namespace App\Domain\Canonical;

/**
 * Customer prices to create, or the one to replace an existing row with
 * ([ESB-070]). A create sends every line; an update has exactly one (the
 * vendor's PATCH changes one row). Dates are YYYY-MM-DD.
 */
final readonly class CustomerPricelistDraft
{
    /**
     * @param  list<PricelistDraftLine>  $lines
     */
    public function __construct(
        public int $customerId,
        public int $currencyId,
        public string $priceDate,
        public string $expireDate,
        public array $lines,
    ) {}
}
