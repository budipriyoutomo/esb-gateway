<?php

namespace App\Sync;

/**
 * A source reference matched on the target.
 */
final readonly class ResolvedReference
{
    /**
     * @param  int  $targetId  The id to send to the target.
     * @param  string  $matchedOn  The code or name both sides share.
     * @param  string|null  $targetLabel  How the target names it.
     */
    public function __construct(
        public int $targetId,
        public string $matchedOn,
        public ?string $targetLabel = null,
    ) {}
}
