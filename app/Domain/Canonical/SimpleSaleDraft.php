<?php

namespace App\Domain\Canonical;

/**
 * A simple sale to create or replace ([ESB-060]), as validated by
 * SaveSimpleSaleRequest. `cashAccount` is only kept for a cash sale. `vat`
 * is never typed by a person: an update carries the sale's own VAT facility
 * data back so the replace does not drop it. Whether the customer, the
 * stock, the period and the accounts fit is the ERP's to judge.
 */
readonly class SimpleSaleDraft
{
    /**
     * @param  list<SimpleSaleDraftLine>  $lines
     * @param  list<SimpleSaleDraftCost>  $costs
     */
    public function __construct(
        public SimpleSaleType $type,
        public SimpleSalePayment $payment,
        public string $date,
        public int $branchId,
        public int $locationId,
        public int $customerId,
        public int $currencyId,
        public int|float $rate,
        public array $lines,
        public array $costs = [],
        public ?int $customerBranchId = null,
        public ?int $salesRepId = null,
        public ?int $dueDays = null,
        public ?string $cashAccount = null,
        public ?string $customerAddress = null,
        public ?string $vatInvoiceNumber = null,
        public ?string $externalNumber = null,
        public ?string $footNote = null,
        public ?string $notes = null,
        public ?SimpleSaleVat $vat = null,
    ) {}

    public function withVat(?SimpleSaleVat $vat): self
    {
        $values = get_object_vars($this);
        $values['vat'] = $vat;

        return new self(...$values);
    }
}
