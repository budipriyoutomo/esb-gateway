<?php

namespace App\Domain\Canonical;

/**
 * Filters for the customer list ([ESB-074]). Null means "omit this filter".
 * The vendor documents no free-text search: the search is the name filter.
 */
readonly class CustomerQuery
{
    public function __construct(
        public int $page = 1,
        public int $limit = 20,
        /** The ESB's customerName. */
        public ?string $search = null,
        /** The ESB's customerCode. */
        public ?string $code = null,
        public ?bool $activeOnly = null,
    ) {}
}
