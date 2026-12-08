<?php

namespace App\Jobs;

use App\Actions\TransactionSync\PushSyncDocuments as Push;
use App\Models\SyncDocument;
use App\Models\SyncRun;
use App\Sync\SyncDocumentStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Send a sync run's ready copies to the target connection in the background
 * (TODO-sync-transaksi.md Phase 4).
 */
class PushSyncDocuments implements ShouldQueue
{
    use Queueable;

    /**
     * Never retried: a retry would repeat creates whose outcome is unknown.
     */
    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $runId) {}

    public function handle(Push $push): void
    {
        $run = SyncRun::query()->find($this->runId);

        if ($run === null || ! $run->isRunning()) {
            return;
        }

        $push->handle($run);
    }

    /**
     * The worker died mid-run. Whatever it was sending may or may not have
     * reached the target: unconfirmed, for a person to settle.
     */
    public function failed(?Throwable $exception): void
    {
        $run = SyncRun::query()->find($this->runId);

        if ($run === null) {
            return;
        }

        SyncDocument::query()
            ->where('sync_run_id', $run->id)
            ->where('status', SyncDocumentStatus::Sending)
            ->get()
            ->each(fn (SyncDocument $document) => $document->markUnconfirmed(
                sprintf('The push stopped unexpectedly while sending this document. It may or may not exist in %s.', $run->target_connection),
                $run->id,
                $run->user_id,
            ));

        if ($run->isRunning()) {
            $run->stop('The push stopped unexpectedly. Documents it was sending are unconfirmed; settle them before sending again.', $run->counts ?? []);
        }
    }
}
