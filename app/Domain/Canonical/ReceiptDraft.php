<?php

namespace App\Domain\Canonical;

/**
 * A receipt to create or replace ([ESB-064]), already validated. Cash names
 * the cash / bank account and may name a customer; credit names the customer,
 * the credit term and maybe a reference. No total: it is the ERP's.
 */
final readonly class ReceiptDraft
{
    /**
     * @param  list<ReceiptDraftLine>  $lines
     */
    public function __construct(
        public string $date,
        public int $branchId,
        public ReceiptPayment $payment,
        public int $currencyId,
        public int|float $rate,
        public ?string $cashAccount,
        public ?int $customerId,
        public ?int $creditTermDays,
        public ?string $reference,
        public ?string $notes,
        public array $lines,
    ) {}
}
