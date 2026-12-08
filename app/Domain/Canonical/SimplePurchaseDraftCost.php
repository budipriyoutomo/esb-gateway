<?php

namespace App\Domain\Canonical;

/**
 * An additional cost of a SimplePurchaseDraft, booked against a ledger
 * account the provider has.
 */
readonly class SimplePurchaseDraftCost
{
    public function __construct(
        public string $accountNumber,
        public int|float $amount,
        public ?string $notes = null,
    ) {}
}
