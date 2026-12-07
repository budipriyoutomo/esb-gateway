<?php

namespace App\Actions\TransactionSync;

use App\Audit\AuditAction;
use App\Models\AuditLog;
use App\Models\SyncRun;
use App\Sync\SyncDocumentType;
use App\Sync\SyncRunStatus;
use App\Sync\SyncStep;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Open a sync run, unless one is already going for the same type and
 * connection pair (TODO-sync-transaksi.md).
 *
 * One run per pair at a time, whatever its step, so a pull, a validation and
 * (later) a push never work on the same stored copies at once. An atomic
 * cache lock decides between two simultaneous requests: a row lock cannot,
 * because when no run exists there is no row to lock.
 */
class StartSyncRun
{
    private const LOCK_SECONDS = 10;

    /**
     * @param  array<string, mixed>  $filters
     * @param  AuditAction|null  $audit  Recorded with the run, in the same
     *                                   transaction, when given.
     * @return SyncRun|null null when a run for the pair is still going.
     */
    public function start(
        SyncStep $step,
        SyncDocumentType $type,
        string $source,
        string $target,
        array $filters,
        ?int $userId,
        ?AuditAction $audit = null,
    ): ?SyncRun {
        $lock = Cache::lock(sprintf('transaction-sync:%s:%s:%s', $type->value, $source, $target), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        try {
            return DB::transaction(function () use ($step, $type, $source, $target, $filters, $userId, $audit): ?SyncRun {
                $running = SyncRun::query()
                    ->where('document_type', $type)
                    ->where('source_connection', $source)
                    ->where('target_connection', $target)
                    ->where('status', SyncRunStatus::Running)
                    ->exists();

                if ($running) {
                    return null;
                }

                $run = SyncRun::query()->create([
                    'step' => $step,
                    'document_type' => $type,
                    'source_connection' => $source,
                    'target_connection' => $target,
                    'filters' => $filters,
                    'status' => SyncRunStatus::Running,
                    'user_id' => $userId,
                    'started_at' => now(),
                ]);

                if ($audit !== null) {
                    AuditLog::record(
                        action: $audit,
                        auditable: $run,
                        metadata: [
                            'run_id' => $run->id,
                            'step' => $step->value,
                            'document_type' => $type->value,
                            'source_connection' => $source,
                            'target_connection' => $target,
                            'filters' => $filters,
                        ],
                    );
                }

                return $run;
            });
        } finally {
            $lock->release();
        }
    }
}
