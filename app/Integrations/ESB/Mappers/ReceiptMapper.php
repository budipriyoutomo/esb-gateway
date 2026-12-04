<?php

namespace App\Integrations\ESB\Mappers;

use App\Domain\Canonical\Receipt;
use App\Domain\Canonical\ReceiptLine;
use App\Domain\Canonical\ReceiptPayment;
use App\Domain\Canonical\ReceiptQuery;
use App\Domain\Canonical\ReceiptSummary;
use App\Integrations\ESB\Clients\ReceiptClient;
use App\Integrations\ESB\Mappers\Concerns\ReadsEsbValues;

/**
 * The ESB Core receipt reads onto the canonical shape ([ESB-062]). The
 * vendor's examples are zero-valued, so 0 / "" ids and texts are "none".
 * Amounts are kept as sent, 0 included; a non-number is unknown.
 *
 * The detail carries no receiptNum, statusName or payment name: the number
 * is the one asked for, the names come from the documented ids.
 */
class ReceiptMapper
{
    use ReadsEsbValues;

    /**
     * @param  array<mixed>  $rows
     * @return list<ReceiptSummary>
     */
    public function summariesFromRows(array $rows): array
    {
        $receipts = [];

        foreach ($rows as $row) {
            $receipt = is_array($row) ? $this->summaryFromRow($row) : null;

            if ($receipt !== null) {
                $receipts[] = $receipt;
            }
        }

        return $receipts;
    }

    /**
     * A list row, or null when it carries no number.
     *
     * @param  array<mixed>  $row
     */
    public function summaryFromRow(array $row): ?ReceiptSummary
    {
        $number = $this->nullableString($row['receiptNum'] ?? null);

        if ($number === null) {
            return null;
        }

        $statusId = $this->nullableId($row['statusID'] ?? null);

        return new ReceiptSummary(
            provider: ReceiptClient::PROVIDER,
            number: $number,
            date: $this->nullableString($row['receiptDate'] ?? null),
            branchName: $this->nullableString($row['branchName'] ?? null),
            customerName: $this->nullableString($row['customerName'] ?? null),
            paymentName: $this->nullableString($row['paymentType'] ?? null),
            total: $this->number($row['grandTotal'] ?? null),
            statusId: $statusId,
            statusName: $this->statusName($row['statusName'] ?? null, $statusId),
            notes: $this->nullableString($row['additionalInfo'] ?? null),
        );
    }

    /**
     * The detail result for the receipt asked for, or null when it is empty.
     *
     * @param  array<mixed>  $r
     */
    public function fromDetail(array $r, string $number): ?Receipt
    {
        if ($r === []) {
            return null;
        }

        $statusId = $this->nullableId($r['statusID'] ?? null);
        $paymentId = $this->nullableId($r['paymentID'] ?? null);

        return new Receipt(
            provider: ReceiptClient::PROVIDER,
            number: $this->nullableString($r['receiptNum'] ?? null) ?? $number,
            date: $this->nullableString($r['receiptDate'] ?? null),
            dueDate: $this->nullableString($r['receiptDueDate'] ?? null),
            branchId: $this->nullableId($r['branchID'] ?? null),
            customerId: $this->nullableId($r['customerID'] ?? null),
            customerName: $this->nullableString($r['customerName'] ?? null),
            paymentId: $paymentId,
            paymentName: $paymentId === null ? null : ReceiptPayment::tryFrom($paymentId)?->label(),
            creditTermDays: $this->positiveIntOrNull($r['creditTerm'] ?? null),
            currencyId: $this->nullableId($r['currencyID'] ?? null),
            currencyName: $this->nullableString($r['currencyName'] ?? null),
            currencySign: $this->nullableString($r['currencySign'] ?? null),
            rate: $this->number($r['rate'] ?? null),
            cashAccountNumber: $this->nullableString($r['receiptCoa'] ?? null),
            cashAccountName: $this->nullableString($r['receiptCoaDescription'] ?? null),
            reference: $this->nullableString($r['reference'] ?? null),
            notes: $this->nullableString($r['additionalInfo'] ?? null),
            total: $this->number($r['grandTotal'] ?? null),
            statusId: $statusId,
            statusName: $this->statusName($r['statusName'] ?? null, $statusId),
            attachments: $this->attachments($r['imageAttachments'] ?? null),
            lines: $this->lines($r['receiptDetail'] ?? null),
            createdBy: $this->nullableString($r['createdBy'] ?? null),
            createdAt: $this->nullableString($r['createdDate'] ?? null),
            editedBy: $this->nullableString($r['editedBy'] ?? null),
            editedAt: $this->nullableString($r['editedDate'] ?? null),
            authorizedBy: $this->nullableString($r['authorizedBy'] ?? null),
            authorizedAt: $this->nullableString($r['authorizedDate'] ?? null),
        );
    }

    private function statusName(mixed $name, ?int $statusId): ?string
    {
        return $this->nullableString($name)
            ?? ($statusId === null ? null : (ReceiptQuery::STATUSES[$statusId] ?? null));
    }

    /**
     * A line without an account number cannot be attributed -- the vendor's
     * placeholder is one -- so it is skipped.
     *
     * @return list<ReceiptLine>
     */
    private function lines(mixed $rows): array
    {
        $lines = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $account = is_array($row) ? $this->nullableString($row['coaNo'] ?? null) : null;

            if ($account === null) {
                continue;
            }

            $lines[] = new ReceiptLine(
                branchId: $this->nullableId($row['branchID'] ?? null),
                accountNumber: $account,
                accountName: $this->nullableString($row['coaDescription'] ?? null),
                description: $this->nullableString($row['description'] ?? null),
                amount: $this->number($row['amount'] ?? null),
            );
        }

        return $lines;
    }

    /**
     * @return list<string>
     */
    private function attachments(mixed $urls): array
    {
        return array_values(array_filter(
            array_map(fn (mixed $url): ?string => $this->nullableString(is_string($url) ? trim($url) : null), is_array($urls) ? $urls : []),
            static fn (?string $url): bool => $url !== null,
        ));
    }

    private function number(mixed $value): ?float
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (float) $value : null;
    }
}
