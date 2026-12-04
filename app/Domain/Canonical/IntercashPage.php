<?php

namespace App\Domain\Canonical;

/**
 * One page of the intercash list.
 */
final readonly class IntercashPage
{
    /**
     * @param  list<IntercashSummary>  $transfers
     */
    public function __construct(
        public array $transfers,
        public ?Pagination $pagination,
    ) {}
}
