<?php

namespace App\Models;

use App\Sync\Masters\SyncMasterAction;
use App\Sync\Masters\SyncMasterComparison;
use App\Sync\Masters\SyncMasterStatus;
use App\Sync\Masters\SyncMasterType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A source master record held in the gateway, compared with the target, and
 * sent with the action the operator chose (ADR-036, TODO-master-sync.md).
 *
 * @property int $id
 * @property SyncMasterType $master_type
 * @property string $source_connection
 * @property string $target_connection
 * @property string $source_key
 * @property int|null $source_id
 * @property string $source_label
 * @property array<string, mixed> $payload
 * @property string $payload_hash
 * @property SyncMasterComparison|null $comparison
 * @property array<string, mixed>|null $draft
 * @property int|null $target_id
 * @property array<string, mixed>|null $target_snapshot
 * @property list<array{field: string, label: string, target: mixed, source: mixed}>|null $differences
 * @property list<string>|null $notes
 * @property list<string>|null $block_reasons
 * @property string|null $compared_hash
 * @property SyncMasterStatus $status
 * @property SyncMasterAction|null $chosen_action
 * @property string|null $last_error
 * @property Carbon|null $pulled_at
 * @property Carbon|null $compared_at
 * @property Carbon|null $sent_at
 * @property int|null $sync_master_run_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SyncMasterRecord extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'master_type' => SyncMasterType::class,
            'source_id' => 'integer',
            'payload' => 'array',
            'comparison' => SyncMasterComparison::class,
            'draft' => 'array',
            'target_id' => 'integer',
            'target_snapshot' => 'array',
            'differences' => 'array',
            'notes' => 'array',
            'block_reasons' => 'array',
            'status' => SyncMasterStatus::class,
            'chosen_action' => SyncMasterAction::class,
            'pulled_at' => 'datetime',
            'compared_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * The actions the operator may choose now: those the comparison offers,
     * while no send is unsettled.
     *
     * @return list<SyncMasterAction>
     */
    public function availableActions(): array
    {
        if ($this->comparison === null || ! $this->status->isSettled() || $this->compared_hash === null) {
            return [];
        }

        return $this->comparison->actions();
    }

    /**
     * @return HasMany<SyncMasterRecordEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(SyncMasterRecordEvent::class);
    }

    /**
     * @return BelongsTo<SyncMasterRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(SyncMasterRun::class, 'sync_master_run_id');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function recordEvent(string $event, ?SyncMasterStatus $from, ?SyncMasterStatus $to, ?int $userId, ?int $runId, array $context = []): void
    {
        SyncMasterRecordEvent::query()->create([
            'sync_master_record_id' => $this->id,
            'event' => $event,
            'from_status' => $from?->value,
            'to_status' => $to?->value,
            'user_id' => $userId,
            'sync_master_run_id' => $runId,
            'context' => $context,
        ]);
    }
}
