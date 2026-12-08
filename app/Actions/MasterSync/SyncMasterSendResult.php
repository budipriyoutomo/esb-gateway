<?php

namespace App\Actions\MasterSync;

/**
 * The outcome of a send, with a message the operator can act on.
 */
final readonly class SyncMasterSendResult
{
    public function __construct(
        public SyncMasterSendOutcome $outcome,
        public string $message,
    ) {}
}
