<?php

namespace App\Jobs;

use App\Actions\MasterSync\PullSyncMasters as Pull;
use App\Actions\MasterSync\StartMasterSyncRun;
use App\Models\SyncMasterRun;
use App\Sync\Masters\SyncMasterStep;
use App\Sync\SyncRunStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Pull a master sync run's records from the source in the background, then
 * queue a comparison with the target (ADR-036). A stopped pull queues none.
 */
class PullSyncMasters implements ShouldQueue
{
    use Queueable;

    /** Reads only; the operator pulls again instead of a retry. */
    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $runId) {}

    public function handle(Pull $pull, StartMasterSyncRun $start): void
    {
        $run = SyncMasterRun::query()->find($this->runId);

        if ($run === null || ! $run->isRunning()) {
            return;
        }

        $pull->handle($run);

        if ($run->refresh()->status !== SyncRunStatus::Finished) {
            return;
        }

        $compare = $start->start(
            SyncMasterStep::Compare,
            $run->master_type,
            $run->source_connection,
            $run->target_connection,
            [],
            $run->user_id,
        );

        if ($compare !== null) {
            CompareSyncMasters::dispatch($compare->id);
        }
    }

    /** A run left `running` would block every later run for the pair. */
    public function failed(?Throwable $exception): void
    {
        $run = SyncMasterRun::query()->find($this->runId);

        if ($run !== null && $run->isRunning()) {
            $run->stop('The pull stopped unexpectedly. What was pulled before it is kept; pull again to continue.', $run->counts ?? []);
        }
    }
}
