<?php

namespace App\Domain\Canonical;

/**
 * An additional cost of a PurchaseInvoiceDraft, booked against a ledger
 * account the provider has.
 */
readonly class PurchaseInvoiceDraftCost
{
    public function __construct(
        public string $accountNumber,
        public int|float $amount,
    ) {}
}
