<?php

namespace App\Jobs;

use App\Actions\TransactionSync\ValidateSyncDocuments as Validate;
use App\Models\SyncRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Validate a sync run's pair against the target connection in the background
 * (TODO-sync-transaksi.md Phase 3).
 *
 * Queued after every finished pull, and by "Validate again".
 */
class ValidateSyncDocuments implements ShouldQueue
{
    use Queueable;

    /**
     * Validation only reads; the operator validates again instead of a
     * retry repeating every read.
     */
    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $runId) {}

    public function handle(Validate $validate): void
    {
        $run = SyncRun::query()->find($this->runId);

        if ($run === null || ! $run->isRunning()) {
            return;
        }

        $validate->handle($run);
    }

    /**
     * A run left `running` would block every later run for the same pair.
     */
    public function failed(?Throwable $exception): void
    {
        $run = SyncRun::query()->find($this->runId);

        if ($run !== null && $run->isRunning()) {
            $run->stop('The validation stopped unexpectedly. Validate again to continue.', $run->counts ?? []);
        }
    }
}
