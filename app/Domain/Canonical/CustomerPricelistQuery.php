<?php

namespace App\Domain\Canonical;

/**
 * Filters for the customer pricelist ([ESB-070]). Null means "omit this
 * filter". The vendor documents no free-text search: customer and product
 * names are separate filters.
 */
readonly class CustomerPricelistQuery
{
    public function __construct(
        public int $page = 1,
        public int $limit = 20,
        /** The ESB's customerName. */
        public ?string $customer = null,
        /** The ESB's productName. */
        public ?string $product = null,
    ) {}
}
