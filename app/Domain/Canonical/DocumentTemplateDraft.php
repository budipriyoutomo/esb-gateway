<?php

namespace App\Domain\Canonical;

/**
 * A document template to create ([ESB-016]). Values are already validated.
 *
 * The create screen sets only name, type, active, branches and lines. The
 * vendor's other optional fields -- cost centers, supplier, currency,
 * destination branch, auto transfer, allow zero pricelist -- are set only by
 * the master sync, which copies them from another company: there is no
 * picker for the ids, and the flags' meanings are undocumented (TBD). Unset
 * (null, or no cost centers) is not sent.
 */
readonly class DocumentTemplateDraft
{
    /**
     * @param  list<int>  $branchIds
     * @param  list<DocumentTemplateDraftLine>  $lines
     * @param  list<int>  $costCenterIds
     */
    public function __construct(
        public string $name,
        public DocumentTemplateType $type,
        public bool $active,
        public array $branchIds,
        public array $lines,
        public ?bool $autoTransfer = null,
        public ?bool $allowZeroPricelist = null,
        public ?int $supplierId = null,
        public ?int $currencyId = null,
        public ?int $destinationBranchId = null,
        public array $costCenterIds = [],
    ) {}
}
