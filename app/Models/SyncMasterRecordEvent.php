<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * One thing that happened to a stored master record: pulled, compared, sent,
 * refused, or left unsettled.
 *
 * Append-only, like audit_logs (ADR-012).
 *
 * @property int $id
 * @property int $sync_master_record_id
 * @property string $event
 * @property string|null $from_status
 * @property string|null $to_status
 * @property int|null $user_id
 * @property int|null $sync_master_run_id
 * @property array<string, mixed>|null $context
 * @property Carbon|null $created_at
 */
class SyncMasterRecordEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('Sync master record events are append-only and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('Sync master record events are append-only and cannot be deleted.');
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'context' => 'array',
        ];
    }

    /**
     * @return BelongsTo<SyncMasterRecord, $this>
     */
    public function record(): BelongsTo
    {
        return $this->belongsTo(SyncMasterRecord::class, 'sync_master_record_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
