<?php

namespace App\Actions\MasterSync;

use App\Audit\AuditAction;
use App\Models\AuditLog;
use App\Models\SyncMasterRun;
use App\Sync\Masters\SyncMasterStep;
use App\Sync\Masters\SyncMasterType;
use App\Sync\SyncRunStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Open a master sync run, unless one is already going for the same type and
 * connection pair (ADR-036). As StartSyncRun for transactions: one run per
 * pair at a time, whatever its step, decided by an atomic cache lock.
 */
class StartMasterSyncRun
{
    private const LOCK_SECONDS = 10;

    /**
     * @param  array<string, mixed>  $filters
     * @return SyncMasterRun|null null when a run for the pair is still going.
     */
    public function start(
        SyncMasterStep $step,
        SyncMasterType $type,
        string $source,
        string $target,
        array $filters,
        ?int $userId,
        ?AuditAction $audit = null,
    ): ?SyncMasterRun {
        $lock = Cache::lock(sprintf('master-sync:%s:%s:%s', $type->value, $source, $target), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return null;
        }

        try {
            return DB::transaction(function () use ($step, $type, $source, $target, $filters, $userId, $audit): ?SyncMasterRun {
                $running = SyncMasterRun::query()
                    ->where('master_type', $type)
                    ->where('source_connection', $source)
                    ->where('target_connection', $target)
                    ->where('status', SyncRunStatus::Running)
                    ->exists();

                if ($running) {
                    return null;
                }

                $run = SyncMasterRun::query()->create([
                    'step' => $step,
                    'master_type' => $type,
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
                        actorId: $userId,
                        metadata: [
                            'run_id' => $run->id,
                            'step' => $step->value,
                            'master_type' => $type->value,
                            'source_connection' => $source,
                            'target_connection' => $target,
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
