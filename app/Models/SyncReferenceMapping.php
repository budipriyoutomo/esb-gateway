<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a source reference was matched to on the target, for one connection
 * pair (TODO-sync-transaksi.md Phase 3, B1 "match by code").
 *
 * Written only after a match succeeded; a failed match is looked up again
 * next time. See App\Sync\ReferenceResolver.
 *
 * @property int $id
 * @property string $source_connection
 * @property string $target_connection
 * @property string $reference_type
 * @property string $source_key
 * @property string $matched_on
 * @property int $target_id
 * @property string|null $target_label
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SyncReferenceMapping extends Model
{
    protected $table = 'sync_reference_map';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'target_id' => 'integer',
        ];
    }
}
