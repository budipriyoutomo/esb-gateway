<?php

namespace App\Actions\MasterSync;

/**
 * What became of an operator's request to send one master record.
 */
enum SyncMasterSendOutcome: string
{
    /** Written on the target. */
    case Sent = 'sent';

    /** The target refused it for the record's own sake; it may be sent again. */
    case Failed = 'failed';

    /** No answer says what happened; someone must look in the target. */
    case Unconfirmed = 'unconfirmed';

    /** The target or the source changed since the operator looked; nothing was sent. */
    case Stale = 'stale';

    /** The comparison does not offer this action now; nothing was sent. */
    case NotAllowed = 'not_allowed';

    /** Another run for the same type and pair is going; nothing was sent. */
    case Busy = 'busy';

    /** A refusal every record would share (token, rights, configuration); nothing was written. */
    case Stopped = 'stopped';

    public function wasWritten(): bool
    {
        return $this === self::Sent;
    }
}
