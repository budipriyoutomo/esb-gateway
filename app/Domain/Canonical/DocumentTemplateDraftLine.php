<?php

namespace App\Domain\Canonical;

/**
 * One product of a document template to create ([ESB-016]).
 *
 * The vendor's optional `mode` ("+"/"-"), `requestProcessID` (0-3) and line
 * `flagActive` are set only by the master sync, which copies them from
 * another company; the create screen leaves them unset, as their meanings
 * are undocumented (TBD). Unset is not sent.
 */
readonly class DocumentTemplateDraftLine
{
    public function __construct(
        public int $productDetailId,
        public string $name,
        public ?int $purposeId = null,
        public ?int $requestProcessId = null,
        public ?string $mode = null,
        public ?bool $active = null,
    ) {}
}
