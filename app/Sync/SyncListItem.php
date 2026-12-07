<?php

namespace App\Sync;

/**
 * A document as the source's list describes it.
 */
final readonly class SyncListItem
{
    public function __construct(
        public string $number,
        public ?string $date = null,
        public ?int $branchId = null,
        public ?string $branchName = null,
        public ?int $statusId = null,
        public ?string $statusName = null,
    ) {}
}
