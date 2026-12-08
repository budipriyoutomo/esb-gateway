<?php

namespace App\Jobs;

use App\Actions\MasterSync\CompareSyncMasters as Compare;
use App\Models\SyncMasterRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Compare a master sync pair's records with the target in the background
 * (ADR-036). Queued after every finished pull, and by "Compare again".
 */
class CompareSyncMasters implements ShouldQueue
{
    use Queueable;

    /** Reads only; the operator compares again instead of a retry. */
    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $runId) {}

    public function handle(Compare $compare): void
    {
        $run = SyncMasterRun::query()->find($this->runId);

        if ($run === null || ! $run->isRunning()) {
            return;
        }

        $compare->handle($run);
    }

    public function failed(?Throwable $exception): void
    {
        $run = SyncMasterRun::query()->find($this->runId);

        if ($run !== null && $run->isRunning()) {
            $run->stop('The comparison stopped unexpectedly. Compare again to continue.', $run->counts ?? []);
        }
    }
}
