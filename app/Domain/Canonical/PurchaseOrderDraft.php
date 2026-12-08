<?php

namespace App\Domain\Canonical;

/**
 * A purchase order as the gateway sends it to a provider for a create
 * ([ESB-071]). Dates are YYYY-MM-DD. `purchaseRequestNumbers` are the
 * requests the order is raised from, on the provider it is created on.
 *
 * Only the transaction sync creates purchase orders (ADR-035); the gateway
 * has no purchase order form. Cost center, project, supplier branch and the
 * supplier's contact person are not sent.
 */
readonly class PurchaseOrderDraft
{
    /**
     * @param  list<PurchaseOrderDraftLine>  $lines
     * @param  list<string>  $purchaseRequestNumbers
     */
    public function __construct(
        public int $branchId,
        public int $supplierId,
        public int $currencyId,
        public int|float $rate,
        public string $date,
        public string $requiredDate,
        public array $lines,
        public ?string $notes = null,
        public ?string $footNote = null,
        public ?int $dueDays = null,
        public bool $importDocument = false,
        public array $purchaseRequestNumbers = [],
    ) {}
}
