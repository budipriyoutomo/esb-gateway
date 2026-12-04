<?php

namespace App\Domain\Canonical;

/**
 * One intercash transfer ([ESB-066]) with both sides: branch, account,
 * currency, rate and total. Amounts, totals and rates are the ERP's -- the
 * gateway converts nothing. People are named by full name where the ERP
 * gives one.
 */
readonly class Intercash extends IntercashSummary
{
    /**
     * @param  list<string>  $attachments
     */
    public function __construct(
        string $provider,
        string $number,
        ?string $date,
        ?int $sourceBranchId,
        ?string $sourceBranchName,
        ?string $sourceAccountNumber,
        ?int $destinationBranchId,
        ?string $destinationBranchName,
        ?string $destinationAccountNumber,
        ?float $sourceTotal,
        ?int $statusId,
        ?string $statusName,
        ?string $notes,
        public ?float $amount,
        public ?string $sourceAccountName,
        public ?int $sourceCurrencyId,
        public ?string $sourceCurrencySign,
        public ?float $sourceRate,
        public ?string $destinationAccountName,
        public ?int $destinationCurrencyId,
        public ?string $destinationCurrencySign,
        public ?float $destinationRate,
        public ?float $destinationTotal,
        public ?float $otherExpenses,
        public ?string $otherExpensesAccountNumber,
        public ?string $otherExpensesAccountName,
        public array $attachments = [],
        public ?string $createdBy = null,
        public ?string $createdAt = null,
        public ?string $editedBy = null,
        public ?string $editedAt = null,
        public ?string $authorizedBy = null,
        public ?string $authorizedAt = null,
    ) {
        parent::__construct(
            $provider,
            $number,
            $date,
            $sourceBranchId,
            $sourceBranchName,
            $sourceAccountNumber,
            $destinationBranchId,
            $destinationBranchName,
            $destinationAccountNumber,
            $sourceTotal,
            $statusId,
            $statusName,
            $notes,
        );
    }
}
