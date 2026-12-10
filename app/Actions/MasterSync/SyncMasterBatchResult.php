<?php

namespace App\Actions\MasterSync;

/**
 * What became of a batch of master record sends: how many ended how, and,
 * when the batch stopped early, at which record and why.
 */
final readonly class SyncMasterBatchResult
{
    /**
     * @param  array<string, int>  $counts  By SyncMasterSendOutcome value, plus `not_sent`
     *                                      for the records after a stop.
     */
    public function __construct(
        public array $counts,
        public ?string $stoppedAt = null,
        public ?string $stopReason = null,
    ) {}

    public function count(SyncMasterSendOutcome|string $outcome): int
    {
        return $this->counts[$outcome instanceof SyncMasterSendOutcome ? $outcome->value : $outcome] ?? 0;
    }

    public function stopped(): bool
    {
        return $this->stopReason !== null;
    }
}
