<?php

namespace App\Domain\Canonical;

/**
 * One additional cost of a SimpleSaleDraft. $id is the ERP's row it
 * replaces, if any.
 */
readonly class SimpleSaleDraftCost
{
    public function __construct(
        public ?int $id,
        public string $accountNumber,
        public int|float $amount,
        public string $notes,
    ) {}
}
