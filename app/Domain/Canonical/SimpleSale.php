<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One simple sale with its items and additional costs ([ESB-058]). People
 * are named by full name where the ERP gives one. Totals and taxes are the
 * ERP's.
 */
readonly class SimpleSale implements JsonSerializable
{
    /**
     * @param  list<SimpleSaleLine>  $lines
     * @param  list<SimpleSaleCost>  $costs
     */
    public function __construct(
        public string $provider,
        public string $number,
        public ?string $date,
        public ?int $typeId,
        public ?string $typeName,
        public ?int $branchId,
        public ?string $branchName,
        public ?int $locationId,
        public ?string $locationName,
        public ?int $customerId,
        public ?string $customerName,
        public ?int $customerBranchId,
        public ?string $customerBranchName,
        public ?string $customerAddress,
        public ?string $customerPicName,
        public ?string $customerPicPhone,
        public ?int $salesRepId,
        public ?string $salesRepName,
        public ?int $paymentId,
        public ?string $paymentName,
        public ?string $cashAccountNumber,
        public ?string $cashAccountName,
        public ?int $dueDays,
        public ?int $currencyId,
        public ?string $currencySign,
        public ?float $rate,
        public ?string $vatInvoiceNumber,
        public ?string $externalNumber,
        public ?string $footNote,
        public ?string $notes,
        public ?float $costTotal,
        public ?float $total,
        public ?int $statusId,
        public ?string $statusName,
        public ?SimpleSaleVat $vat = null,
        public array $lines = [],
        public array $costs = [],
        public ?string $createdBy = null,
        public ?string $createdAt = null,
        public ?string $editedBy = null,
        public ?string $editedAt = null,
        public ?string $authorizedBy = null,
        public ?string $authorizedAt = null,
    ) {}

    public function type(): ?SimpleSaleType
    {
        return $this->typeId === null ? null : SimpleSaleType::tryFrom($this->typeId);
    }

    public function payment(): ?SimpleSalePayment
    {
        return $this->paymentId === null ? null : SimpleSalePayment::tryFrom($this->paymentId);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
