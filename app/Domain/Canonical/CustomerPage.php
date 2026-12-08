<?php

namespace App\Domain\Canonical;

/**
 * One page of customers, plus the page state that produced it.
 */
readonly class CustomerPage
{
    /**
     * @param  list<CustomerSummary>  $customers
     */
    public function __construct(
        public array $customers,
        public ?Pagination $pagination = null,
    ) {}
}
