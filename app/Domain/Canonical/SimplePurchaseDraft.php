<?php

namespace App\Domain\Canonical;

/**
 * A simple purchase as the gateway sends it to a provider for a create
 * ([ESB-073]). Dates are YYYY-MM-DD. `paymentId` is 1 (cash, paid from
 * `cashAccountNumber`) or 2 (credit, `dueDays` of credit). With no lines the
 * purchase is of costs only.
 *
 * Only the transaction sync creates simple purchases (ADR-035); the gateway
 * has no simple purchase form. Cost center, project, the supplier's contact
 * person and expiry dates are not sent.
 */
readonly class SimplePurchaseDraft
{
    public const PAYMENT_CASH = 1;

    public const PAYMENT_CREDIT = 2;

    /**
     * @param  list<SimplePurchaseDraftLine>  $lines
     * @param  list<SimplePurchaseDraftCost>  $costs
     */
    public function __construct(
        public int $branchId,
        public int $locationId,
        public int $supplierId,
        public int $currencyId,
        public int|float $rate,
        public string $date,
        public int $paymentId,
        public array $lines,
        public array $costs = [],
        public ?string $notes = null,
        public ?string $cashAccountNumber = null,
        public ?string $dueDate = null,
        public ?int $dueDays = null,
        public ?string $supplierInvoiceNumber = null,
    ) {}
}
