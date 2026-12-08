<?php

namespace App\Domain\Canonical;

/**
 * One page of customer prices, plus the page state that produced it.
 */
readonly class CustomerPricelistPage
{
    /**
     * @param  list<CustomerPricelistEntry>  $entries
     */
    public function __construct(
        public array $entries,
        public ?Pagination $pagination = null,
    ) {}
}
