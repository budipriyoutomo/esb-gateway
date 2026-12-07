<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * One thing that happened to a stored copy: pulled, re-pulled, changed at the
 * source, and later validated, sent, or settled by hand.
 *
 * Append-only, like audit_logs (ADR-012): the history of a document that may
 * already be in another company's books must not be rewritable.
 *
 * @property int $id
 * @property int $sync_document_id
 * @property string $event
 * @property string|null $from_status
 * @property string|null $to_status
 * @property int|null $user_id
 * @property int|null $sync_run_id
 * @property array<string, mixed>|null $context
 * @property Carbon|null $created_at
 */
class SyncDocumentEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new RuntimeException('Sync document events are append-only and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new RuntimeException('Sync document events are append-only and cannot be deleted.');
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
     * @return BelongsTo<SyncDocument, $this>
     */
    public function document(): BelongsTo
    {
        return $this->belongsTo(SyncDocument::class, 'sync_document_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
