<?php

namespace App\Models;

use App\Sync\SyncDocumentStatus;
use App\Sync\SyncDocumentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A transaction pulled from the source connection, and what became of it on
 * the target (TODO-sync-transaksi.md, Usulan §6.4).
 *
 * The payload is the canonical document exactly as pulled. Nothing in the
 * interface edits it: once sent, it is the evidence of what the target
 * received.
 *
 * @property int $id
 * @property SyncDocumentType $document_type
 * @property string $source_connection
 * @property string $target_connection
 * @property string $source_number
 * @property Carbon|null $source_date
 * @property int|null $source_branch_id
 * @property string|null $source_branch_name
 * @property int|null $source_status_id
 * @property string|null $source_status_name
 * @property array<string, mixed> $payload
 * @property string $payload_hash
 * @property string|null $latest_source_hash
 * @property array<string, mixed>|null $resolved_payload
 * @property string|null $validated_hash
 * @property SyncDocumentStatus $status
 * @property list<string>|null $block_reasons
 * @property string|null $target_number
 * @property string|null $last_error
 * @property Carbon|null $pulled_at
 * @property Carbon|null $validated_at
 * @property Carbon|null $sent_at
 * @property Carbon|null $approved_at
 * @property int|null $sync_run_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SyncDocument extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'document_type' => SyncDocumentType::class,
            'status' => SyncDocumentStatus::class,
            'source_date' => 'date',
            'source_branch_id' => 'integer',
            'source_status_id' => 'integer',
            'payload' => 'array',
            'resolved_payload' => 'array',
            'block_reasons' => 'array',
            'pulled_at' => 'datetime',
            'validated_at' => 'datetime',
            'sent_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<SyncDocumentEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(SyncDocumentEvent::class);
    }

    /**
     * @return BelongsTo<SyncRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class, 'sync_run_id');
    }

    /**
     * The target may or may not have this document now. It is never sent
     * again on its own; a person settles it (Usulan §6.5).
     */
    public function markUnconfirmed(string $reason, ?int $runId = null, ?int $userId = null): void
    {
        $from = $this->status;

        $this->fill([
            'status' => SyncDocumentStatus::Unconfirmed,
            'last_error' => $reason,
        ])->save();

        SyncDocumentEvent::query()->create([
            'sync_document_id' => $this->id,
            'event' => 'unconfirmed',
            'from_status' => $from->value,
            'to_status' => SyncDocumentStatus::Unconfirmed->value,
            'user_id' => $userId,
            'sync_run_id' => $runId,
            'context' => ['reason' => $reason],
        ]);
    }
}
