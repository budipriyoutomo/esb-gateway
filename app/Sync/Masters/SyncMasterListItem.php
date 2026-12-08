<?php

namespace App\Sync\Masters;

/**
 * A master record as the source's list describes it.
 */
final readonly class SyncMasterListItem
{
    /**
     * @param  array<string, mixed>|null  $payload  The whole record, when the
     *                                              list row already holds it:
     *                                              then no detail is read.
     */
    public function __construct(
        public int $sourceId,
        public string $label,
        public ?array $payload = null,
    ) {}
}
