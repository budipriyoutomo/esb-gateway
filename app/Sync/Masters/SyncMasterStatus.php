<?php

namespace App\Sync\Masters;

/**
 * Where a stored master record is in its send (TODO-master-sync.md §0.3).
 *
 * What the target holds is a separate question, answered by
 * SyncMasterComparison.
 */
enum SyncMasterStatus: string
{
    case Pulled = 'pulled';
    case Compared = 'compared';
    case Sending = 'sending';
    case Synced = 'synced';
    case Failed = 'failed';
    case Unconfirmed = 'unconfirmed';

    /**
     * Whether a pull may replace the stored payload, and a comparison may
     * run. Not while a send is unsettled: the stored record is the evidence
     * of what was (or may have been) written.
     */
    public function isSettled(): bool
    {
        return $this !== self::Sending && $this !== self::Unconfirmed;
    }
}
