<?php

namespace App\Sync\Masters;

/**
 * A target record whose key equals a source record's.
 */
final readonly class SyncMasterTargetRecord
{
    /**
     * @param  array<string, mixed>  $payload  As the target holds it, in the
     *                                         same shape as the draft.
     * @param  list<string>  $notes  Plain facts the operator should know
     *                               before choosing (e.g. inactive there).
     */
    public function __construct(
        public int $id,
        public string $label,
        public array $payload,
        public array $notes = [],
    ) {}
}
