<?php

namespace App\Integrations\ESB\Mappers;

use App\Domain\Canonical\Intercash;
use App\Domain\Canonical\IntercashSummary;
use App\Integrations\ESB\Clients\IntercashClient;
use App\Integrations\ESB\Mappers\Concerns\ReadsEsbValues;

/**
 * The ESB Core intercash reads onto the canonical shape ([ESB-066]). The
 * vendor's examples are zero-valued, so 0 / "" ids and texts are "none".
 * Amounts, totals and rates are kept as sent; a non-number is unknown.
 */
class IntercashMapper
{
    use ReadsEsbValues;

    /**
     * @param  array<mixed>  $rows
     * @return list<IntercashSummary>
     */
    public function summariesFromRows(array $rows): array
    {
        $transfers = [];

        foreach ($rows as $row) {
            $transfer = is_array($row) ? $this->summaryFromRow($row) : null;

            if ($transfer !== null) {
                $transfers[] = $transfer;
            }
        }

        return $transfers;
    }

    /**
     * A list row, or null when it carries no number.
     *
     * @param  array<mixed>  $row
     */
    public function summaryFromRow(array $row): ?IntercashSummary
    {
        $number = $this->nullableString($row['intercashNum'] ?? null);

        if ($number === null) {
            return null;
        }

        return new IntercashSummary(...['provider' => IntercashClient::PROVIDER, 'number' => $number, ...$this->common($row)]);
    }

    /**
     * The detail result, or null when it carries no number.
     *
     * @param  array<mixed>  $r
     */
    public function fromDetail(array $r): ?Intercash
    {
        $number = $this->nullableString($r['intercashNum'] ?? null);

        if ($number === null) {
            return null;
        }

        return new Intercash(...[
            'provider' => IntercashClient::PROVIDER,
            'number' => $number,
            ...$this->common($r),
            'amount' => $this->number($r['amount'] ?? null),
            'sourceAccountName' => $this->nullableString($r['sourceCoaDescription'] ?? null),
            'sourceCurrencyId' => $this->nullableId($r['sourceCurrencyID'] ?? null),
            'sourceCurrencySign' => $this->nullableString($r['sourceCurrencySign'] ?? null),
            'sourceRate' => $this->number($r['sourceRate'] ?? null),
            'destinationAccountName' => $this->nullableString($r['destinationCoaDescription'] ?? null),
            'destinationCurrencyId' => $this->nullableId($r['destinationCurrencyID'] ?? null),
            'destinationCurrencySign' => $this->nullableString($r['destinationCurrencySign'] ?? null),
            'destinationRate' => $this->number($r['destinationRate'] ?? null),
            'destinationTotal' => $this->number($r['destinationTotal'] ?? null),
            'otherExpenses' => $this->number($r['otherExpenses'] ?? null),
            'otherExpensesAccountNumber' => $this->nullableString($r['otherExpensesCoaNo'] ?? null),
            'otherExpensesAccountName' => $this->nullableString($r['otherExpensesCoaDescription'] ?? null),
            'attachments' => $this->attachments($r['imageUrls'] ?? null),
            'createdBy' => $this->person($r['creatorName'] ?? null, $r['createdBy'] ?? null),
            'createdAt' => $this->nullableString($r['createdDate'] ?? null),
            'editedBy' => $this->person($r['editorName'] ?? null, $r['editedBy'] ?? null),
            'editedAt' => $this->nullableString($r['editedDate'] ?? null),
            'authorizedBy' => $this->person($r['authorizerName'] ?? null, $r['authorizedBy'] ?? null),
            'authorizedAt' => $this->nullableString($r['authorizedDate'] ?? null),
        ]);
    }

    /**
     * The fields the list row and the detail share.
     *
     * @param  array<mixed>  $r
     * @return array{date: ?string, sourceBranchId: ?int, sourceBranchName: ?string, sourceAccountNumber: ?string, destinationBranchId: ?int, destinationBranchName: ?string, destinationAccountNumber: ?string, sourceTotal: ?float, statusId: ?int, statusName: ?string, notes: ?string}
     */
    private function common(array $r): array
    {
        return [
            'date' => $this->nullableString($r['intercashDate'] ?? null),
            'sourceBranchId' => $this->nullableId($r['sourceBranchID'] ?? null),
            'sourceBranchName' => $this->nullableString($r['sourceBranchName'] ?? null),
            'sourceAccountNumber' => $this->nullableString($r['sourceCoaNo'] ?? null),
            'destinationBranchId' => $this->nullableId($r['destinationBranchID'] ?? null),
            'destinationBranchName' => $this->nullableString($r['destinationBranchName'] ?? null),
            'destinationAccountNumber' => $this->nullableString($r['destinationCoaNo'] ?? null),
            'sourceTotal' => $this->number($r['sourceTotal'] ?? null),
            'statusId' => $this->nullableId($r['statusID'] ?? null),
            'statusName' => $this->nullableString($r['statusName'] ?? null),
            'notes' => $this->nullableString($r['additionalInfo'] ?? null),
        ];
    }

    /**
     * The full name, else the username.
     */
    private function person(mixed $fullName, mixed $username): ?string
    {
        return $this->nullableString($fullName) ?? $this->nullableString($username);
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
