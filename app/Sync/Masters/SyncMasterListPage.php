<?php

namespace App\Sync\Masters;

/**
 * One page of a source's master list, reduced to what a pull needs.
 */
final readonly class SyncMasterListPage
{
    /**
     * @param  list<SyncMasterListItem>  $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public bool $hasMorePages,
    ) {}
}
