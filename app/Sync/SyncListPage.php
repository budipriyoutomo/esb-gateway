<?php

namespace App\Sync;

/**
 * One page of a source list, reduced to what a pull needs.
 */
final readonly class SyncListPage
{
    /**
     * @param  list<SyncListItem>  $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public bool $hasMorePages,
    ) {}
}
