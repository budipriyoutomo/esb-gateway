<?php

namespace App\Sync;

/**
 * Where a stored copy stands (TODO-sync-transaksi.md §0.3).
 *
 *   pulled ──validate──► ready ──push──► sending ──► synced ──► approved
 *                          │                  ├──► failed
 *                       blocked               └──► unconfirmed
 *   changed_at_source: the source changed after the copy was sent.
 */
enum SyncDocumentStatus: string
{
    case Pulled = 'pulled';
    case Ready = 'ready';
    case Blocked = 'blocked';
    case Sending = 'sending';
    case Synced = 'synced';
    case Failed = 'failed';
    case Unconfirmed = 'unconfirmed';
    case Approved = 'approved';
    case ChangedAtSource = 'changed_at_source';

    /**
     * A re-pull may replace the stored copy: nothing of it has reached the
     * target yet.
     */
    public function isReplaceable(): bool
    {
        return in_array($this, [self::Pulled, self::Ready, self::Blocked, self::Failed], true);
    }

    /**
     * Validation may (re)build what would be sent: nothing of this copy has
     * reached the target. A failed send is validated again too.
     *
     * @return list<self>
     */
    public static function validatable(): array
    {
        return [self::Pulled, self::Ready, self::Blocked, self::Failed];
    }

    /**
     * The target has (or may have) received this copy, so it is kept as the
     * evidence of what was sent.
     */
    public function isSent(): bool
    {
        return in_array($this, [self::Synced, self::Approved, self::ChangedAtSource], true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
