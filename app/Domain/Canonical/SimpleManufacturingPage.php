<?php

namespace App\Domain\Canonical;

/**
 * One page of the simple manufacturing list.
 */
final readonly class SimpleManufacturingPage
{
    /**
     * @param  list<SimpleManufacturingSummary>  $entries
     */
    public function __construct(
        public array $entries,
        public ?Pagination $pagination,
    ) {}
}
