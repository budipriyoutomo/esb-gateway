<?php

namespace App\Domain\Canonical;

/**
 * One page of the simple sales list.
 */
final readonly class SimpleSalePage
{
    /**
     * @param  list<SimpleSaleSummary>  $sales
     */
    public function __construct(
        public array $sales,
        public ?Pagination $pagination,
    ) {}
}
