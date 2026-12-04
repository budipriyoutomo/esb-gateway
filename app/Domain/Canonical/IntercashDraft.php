<?php

namespace App\Domain\Canonical;

/**
 * An intercash transfer to create or replace ([ESB-068]), already
 * validated. The totals on each side are the ERP's; the gateway converts
 * nothing.
 */
final readonly class IntercashDraft
{
    public function __construct(
        public string $date,
        public int $sourceBranchId,
        public string $sourceAccount,
        public int $sourceCurrencyId,
        public int|float $sourceRate,
        public int $destinationBranchId,
        public string $destinationAccount,
        public int $destinationCurrencyId,
        public int|float $destinationRate,
        public int|float $amount,
        public int|float|null $otherExpenses,
        public ?string $otherExpensesAccount,
        public ?string $notes,
    ) {}
}
