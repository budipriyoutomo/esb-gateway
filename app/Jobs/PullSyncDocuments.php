<?php

namespace App\Jobs;

use App\Actions\TransactionSync\PullSyncDocuments as Pull;
use App\Actions\TransactionSync\StartSyncRun;
use App\Models\SyncRun;
use App\Sync\SyncRunStatus;
use App\Sync\SyncStep;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Pull a sync run's documents from the source connection in the background
 * (TODO-sync-transaksi.md Phase 2).
 *
 * The run was created as `running` by whoever asked; only that run is pulled,
 * and only while it is still running. A pull that finished queues a
 * validation of the same pair on behalf of the same user (Phase 3); a stopped
 * one does not.
 */
class PullSyncDocuments implements ShouldQueue
{
    use Queueable;

    /**
     * A pull only reads, but a retry would repeat up to 500 detail reads for
     * an answer the run already records. The operator pulls again instead.
     */
    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $runId) {}

    public function handle(Pull $pull, StartSyncRun $start): void
    {
        $run = SyncRun::query()->find($this->runId);

        if ($run === null || ! $run->isRunning()) {
            return;
        }

        $pull->handle($run);

        if ($run->refresh()->status !== SyncRunStatus::Finished) {
            return;
        }

        $validation = $start->start(
            SyncStep::Validate,
            $run->document_type,
            $run->source_connection,
            $run->target_connection,
            ['refresh_mapping' => false],
            $run->user_id,
        );

        if ($validation !== null) {
            ValidateSyncDocuments::dispatch($validation->id);
        }
    }

    /**
     * A run left `running` would block every later pull for the same pair.
     */
    public function failed(?Throwable $exception): void
    {
        $run = SyncRun::query()->find($this->runId);

        if ($run !== null && $run->isRunning()) {
            $run->stop('The pull stopped unexpectedly. What was pulled before it is kept; pull again to continue.', $run->counts ?? []);
        }
    }
}
