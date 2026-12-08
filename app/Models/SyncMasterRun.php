<?php

namespace App\Models;

use App\Sync\Masters\SyncMasterStep;
use App\Sync\Masters\SyncMasterType;
use App\Sync\SyncRunStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One pull, comparison or send of a master sync (ADR-036).
 *
 * @property int $id
 * @property SyncMasterStep $step
 * @property SyncMasterType $master_type
 * @property string $source_connection
 * @property string $target_connection
 * @property array<string, mixed> $filters
 * @property SyncRunStatus $status
 * @property array<string, int>|null $counts
 * @property string|null $stopped_reason
 * @property int|null $user_id
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SyncMasterRun extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'step' => SyncMasterStep::class,
            'master_type' => SyncMasterType::class,
            'status' => SyncRunStatus::class,
            'filters' => 'array',
            'counts' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isRunning(): bool
    {
        return $this->status === SyncRunStatus::Running;
    }

    /**
     * @param  array<string, int>  $counts
     */
    public function finish(array $counts): void
    {
        $this->update([
            'status' => SyncRunStatus::Finished,
            'counts' => $counts,
            'finished_at' => now(),
        ]);
    }

    /**
     * @param  array<string, int>  $counts
     */
    public function stop(string $reason, array $counts = []): void
    {
        $this->update([
            'status' => SyncRunStatus::Stopped,
            'counts' => $counts,
            'stopped_reason' => $reason,
            'finished_at' => now(),
        ]);
    }
}
