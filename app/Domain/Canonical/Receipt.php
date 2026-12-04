<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One receipt with its account lines ([ESB-062]): money received into a
 * cash / bank account (cash) or billed to a customer (credit). The vendor's
 * detail names neither the status nor the branches: the status name comes
 * from the documented ids, the branch names from the branch lookup, kept
 * apart from this record. The total and due date are the ERP's.
 */
readonly class Receipt implements JsonSerializable
{
    /**
     * @param  list<string>  $attachments
     * @param  list<ReceiptLine>  $lines
     */
    public function __construct(
        public string $provider,
        public string $number,
        public ?string $date,
        public ?string $dueDate,
        public ?int $branchId,
        public ?int $customerId,
        public ?string $customerName,
        public ?int $paymentId,
        public ?string $paymentName,
        public ?int $creditTermDays,
        public ?int $currencyId,
        public ?string $currencyName,
        public ?string $currencySign,
        public ?float $rate,
        public ?string $cashAccountNumber,
        public ?string $cashAccountName,
        public ?string $reference,
        public ?string $notes,
        public ?float $total,
        public ?int $statusId,
        public ?string $statusName,
        public array $attachments = [],
        public array $lines = [],
        public ?string $createdBy = null,
        public ?string $createdAt = null,
        public ?string $editedBy = null,
        public ?string $editedAt = null,
        public ?string $authorizedBy = null,
        public ?string $authorizedAt = null,
    ) {}

    public function payment(): ?ReceiptPayment
    {
        return $this->paymentId === null ? null : ReceiptPayment::tryFrom($this->paymentId);
    }

    /**
     * The branches the receipt names, header first, each once.
     *
     * @return list<int>
     */
    public function branchIds(): array
    {
        $ids = [$this->branchId, ...array_map(static fn (ReceiptLine $line): ?int => $line->branchId, $this->lines)];

        return array_values(array_unique(array_filter($ids, static fn (?int $id): bool => $id !== null)));
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
