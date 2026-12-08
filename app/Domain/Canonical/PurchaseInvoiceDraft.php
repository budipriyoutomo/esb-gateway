<?php

namespace App\Domain\Canonical;

/**
 * A purchase invoice as the gateway sends it to a provider for a create
 * ([ESB-072]). Dates are YYYY-MM-DD. There is no branch: the provider takes
 * it from the documents the lines are invoiced from.
 *
 * Only the transaction sync creates purchase invoices (ADR-035); the gateway
 * has no purchase invoice form. The totals are the source's figures, sent as
 * they are (null: not given).
 */
readonly class PurchaseInvoiceDraft
{
    /**
     * @param  list<PurchaseInvoiceDraftLine>  $lines
     * @param  list<PurchaseInvoiceDraftCost>  $costs
     */
    public function __construct(
        public int $supplierId,
        public int $currencyId,
        public int|float $rate,
        public string $date,
        public string $dueDate,
        public array $lines,
        public array $costs = [],
        public ?string $notes = null,
        public ?string $supplierInvoiceNumber = null,
        public ?string $taxInvoiceNumber = null,
        public ?int $dueDays = null,
        public int|float|null $referenceTotal = null,
        public int|float|null $costTotal = null,
        public int|float|null $total = null,
    ) {}
}
