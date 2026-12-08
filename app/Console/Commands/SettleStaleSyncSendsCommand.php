<?php

namespace App\Console\Commands;

use App\Models\SyncDocument;
use App\Sync\SyncDocumentStatus;
use Illuminate\Console\Command;

/**
 * Settles transaction sync copies left `sending` (TODO-sync-transaksi.md
 * Phase 4, Usulan §6.5 point 5).
 *
 * A copy stays `sending` only while its push job runs. One still `sending`
 * well after the job's timeout belongs to a worker that died without its
 * failed() hook running. Whether the create reached the target is unknown, so
 * it becomes `unconfirmed` -- never `ready`.
 */
class SettleStaleSyncSendsCommand extends Command
{
    /**
     * Longer than the push job's timeout (30 minutes) plus the write lock.
     */
    public const STALE_AFTER_MINUTES = 60;

    protected $signature = 'transaction-sync:settle-stale';

    protected $description = 'Mark transaction sync copies stuck in "sending" as unconfirmed';

    public function handle(): int
    {
        $stale = SyncDocument::query()
            ->where('status', SyncDocumentStatus::Sending)
            ->where('updated_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->get();

        foreach ($stale as $document) {
            $document->markUnconfirmed(sprintf(
                'Left "sending" for over %d minutes: the push stopped while sending it. It may or may not exist in %s.',
                self::STALE_AFTER_MINUTES,
                $document->target_connection,
            ), $document->sync_run_id);
        }

        $this->info(sprintf('%d stale send(s) marked unconfirmed.', $stale->count()));

        return self::SUCCESS;
    }
}
