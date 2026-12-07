<?php

namespace App\Models;

use App\Sync\SyncDocumentType;
use App\Sync\SyncRunStatus;
use App\Sync\SyncStep;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One pull, validate, or push of a transaction sync (TODO-sync-transaksi.md).
 *
 * @property int $id
 * @property SyncStep $step
 * @property SyncDocumentType $document_type
 * @property string $source_connection
 * @property string $target_connection
 * @property array{date_from?: string, date_to?: string, branch_ids?: list<int>, refresh_mapping?: bool} $filters  A pull's period and branches; a validation's refresh_mapping.
 * @property SyncRunStatus $status
 * @property array<string, int>|null $counts
 * @property string|null $stopped_reason
 * @property int|null $user_id
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SyncRun extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'step' => SyncStep::class,
            'document_type' => SyncDocumentType::class,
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
