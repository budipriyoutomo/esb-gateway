<?php

namespace App\Integrations\ESB\Mappers;

use App\Domain\Canonical\SimpleSale;
use App\Domain\Canonical\SimpleSaleCost;
use App\Domain\Canonical\SimpleSaleLine;
use App\Domain\Canonical\SimpleSaleSummary;
use App\Domain\Canonical\SimpleSaleVat;
use App\Integrations\ESB\Clients\SimpleSaleClient;
use App\Integrations\ESB\Mappers\Concerns\ReadsEsbValues;

/**
 * The ESB Core simple product sales reads onto the canonical shape
 * ([ESB-058]). The vendor's examples are zero-valued, so 0 / "" ids and
 * texts are "none". Prices, taxes and totals are kept as sent, 0 included;
 * a non-number is unknown.
 */
class SimpleSaleMapper
{
    use ReadsEsbValues;

    /**
     * @param  array<mixed>  $rows
     * @return list<SimpleSaleSummary>
     */
    public function summariesFromRows(array $rows): array
    {
        $sales = [];

        foreach ($rows as $row) {
            $sale = is_array($row) ? $this->summaryFromRow($row) : null;

            if ($sale !== null) {
                $sales[] = $sale;
            }
        }

        return $sales;
    }

    /**
     * A list row, or null when it carries no number.
     *
     * @param  array<mixed>  $row
     */
    public function summaryFromRow(array $row): ?SimpleSaleSummary
    {
        $number = $this->nullableString($row['simpleProductSalesNum'] ?? null);

        if ($number === null) {
            return null;
        }

        return new SimpleSaleSummary(
            provider: SimpleSaleClient::PROVIDER,
            number: $number,
            date: $this->nullableString($row['simpleProductSalesDate'] ?? null),
            branchId: $this->nullableId($row['branchID'] ?? null),
            branchName: $this->nullableString($row['branchName'] ?? null),
            customerId: $this->nullableId($row['customerID'] ?? null),
            customerName: $this->nullableString($row['customerName'] ?? null),
            paymentId: $this->nullableId($row['paymentID'] ?? null),
            paymentName: $this->nullableString($row['paymentName'] ?? null),
            currencySign: $this->nullableString($row['currencySign'] ?? null),
            total: $this->number($row['simpleProductSalesTotal'] ?? null),
            vatInvoiceNumber: $this->nullableString($row['vatInvoiceNum'] ?? null),
            statusId: $this->nullableId($row['statusID'] ?? null),
            statusName: $this->nullableString($row['statusName'] ?? null),
            notes: $this->nullableString($row['additionalInfo'] ?? null),
        );
    }

    /**
     * The detail result, or null when it carries no number.
     *
     * @param  array<mixed>  $r
     */
    public function fromDetail(array $r): ?SimpleSale
    {
        $number = $this->nullableString($r['simpleProductSalesNum'] ?? null);

        if ($number === null) {
            return null;
        }

        return new SimpleSale(
            provider: SimpleSaleClient::PROVIDER,
            number: $number,
            date: $this->nullableString($r['simpleProductSalesDate'] ?? null),
            typeId: $this->nullableId($r['productSalesTypeID'] ?? null),
            typeName: $this->nullableString($r['productSalesTypeName'] ?? null),
            branchId: $this->nullableId($r['branchID'] ?? null),
            branchName: $this->nullableString($r['branchName'] ?? null),
            locationId: $this->nullableId($r['locationID'] ?? null),
            locationName: $this->nullableString($r['locationName'] ?? null),
            customerId: $this->nullableId($r['customerID'] ?? null),
            customerName: $this->nullableString($r['customerName'] ?? null),
            customerBranchId: $this->nullableId($r['customerBranchID'] ?? null),
            customerBranchName: $this->nullableString($r['customerBranchName'] ?? null),
            customerAddress: $this->nullableString($r['customerAddress'] ?? null),
            customerPicName: $this->nullableString($r['customerPicName'] ?? null),
            customerPicPhone: $this->nullableString($r['customerPicPhone'] ?? null),
            salesRepId: $this->nullableId($r['salesRepID'] ?? null),
            salesRepName: $this->nullableString($r['salesRepName'] ?? null),
            paymentId: $this->nullableId($r['paymentID'] ?? null),
            paymentName: $this->nullableString($r['paymentName'] ?? null),
            cashAccountNumber: $this->nullableString($r['coaNo'] ?? null),
            cashAccountName: $this->nullableString($r['coaName'] ?? null),
            dueDays: $this->positiveIntOrNull($r['dueDate'] ?? null),
            currencyId: $this->nullableId($r['currencyID'] ?? null),
            currencySign: $this->nullableString($r['currencySign'] ?? null),
            rate: $this->number($r['rate'] ?? null),
            vatInvoiceNumber: $this->nullableString($r['vatInvoiceNum'] ?? null),
            externalNumber: $this->nullableString($r['externalSalesNumber'] ?? null),
            footNote: $this->nullableString($r['footNote'] ?? null),
            notes: $this->nullableString($r['additionalInfo'] ?? null),
            costTotal: $this->number($r['costTotal'] ?? null),
            total: $this->number($r['simpleProductSalesTotal'] ?? null),
            statusId: $this->nullableId($r['statusID'] ?? null),
            statusName: $this->nullableString($r['statusName'] ?? null),
            vat: $this->vat($r['simpleProductSalesVat'] ?? null),
            lines: $this->lines($r['simpleProductSalesDetails'] ?? null),
            costs: $this->costs($r['simpleProductSalesCosts'] ?? null),
            createdBy: $this->person($r['creator'] ?? null, $r['createdBy'] ?? null),
            createdAt: $this->nullableString($r['createdDate'] ?? null),
            editedBy: $this->person($r['editor'] ?? null, $r['editedBy'] ?? null),
            editedAt: $this->nullableString($r['editedDate'] ?? null),
            authorizedBy: $this->person($r['authorizer'] ?? null, $r['authorizedBy'] ?? null),
            authorizedAt: $this->nullableString($r['authorizedDate'] ?? null),
        );
    }

    /**
     * The VAT facility block, or null when it lacks either code (the
     * vendor's all-empty placeholder included): both are required to send
     * it back.
     */
    private function vat(mixed $vat): ?SimpleSaleVat
    {
        if (! is_array($vat)) {
            return null;
        }

        $status = $this->nullableString($vat['statusCode'] ?? null);
        $type = $this->nullableString($vat['transactionTypeCode'] ?? null);

        if ($status === null || $type === null) {
            return null;
        }

        return new SimpleSaleVat(
            statusCode: $status,
            transactionTypeCode: $type,
            additionalInfoId: $this->nullableId($vat['additionalInfoID'] ?? null),
            facilityStampId: $this->nullableId($vat['facilityStampID'] ?? null),
        );
    }

    /**
     * @return list<SimpleSaleLine>
     */
    private function lines(mixed $rows): array
    {
        $lines = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $lines[] = new SimpleSaleLine(
                id: $this->nullableId($row['ID'] ?? null),
                productDetailId: $this->nullableId($row['productDetailID'] ?? null),
                productCode: $this->nullableString($row['productCode'] ?? null),
                productName: $this->nullableString($row['productName'] ?? null),
                uomName: $this->nullableString($row['uomName'] ?? null),
                qty: $this->number($row['qty'] ?? null),
                price: $this->number($row['price'] ?? null),
                discount: $this->number($row['discount'] ?? null),
                discountPercent: $this->number($row['discountPercent'] ?? null),
                taxId: $this->nullableId($row['taxID'] ?? null),
                taxName: $this->nullableString($row['taxName'] ?? null),
                taxRate: $this->number($row['taxRate'] ?? null),
                vatAmount: $this->number($row['vatAmount'] ?? null),
                total: $this->number($row['total'] ?? null),
                luxury: $this->flag($row['flagLuxuryItem'] ?? null),
                notes: $this->nullableString($row['notes'] ?? null),
                stock: $this->number($row['stock'] ?? null),
            );
        }

        return $lines;
    }

    /**
     * A cost without an account number cannot be attributed -- the vendor's
     * placeholder is one -- so it is skipped.
     *
     * @return list<SimpleSaleCost>
     */
    private function costs(mixed $rows): array
    {
        $costs = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $account = is_array($row) ? $this->nullableString($row['coaNo'] ?? null) : null;

            if ($account === null) {
                continue;
            }

            $costs[] = new SimpleSaleCost(
                id: $this->nullableId($row['ID'] ?? null),
                accountNumber: $account,
                accountName: $this->nullableString($row['description'] ?? null),
                amount: $this->number($row['amount'] ?? null),
                notes: $this->nullableString($row['notes'] ?? null),
            );
        }

        return $costs;
    }

    /**
     * The `creator` / `editor` / `authorizer` object's full name, else its
     * username, else the plain username field.
     */
    private function person(mixed $person, mixed $username): ?string
    {
        if (is_array($person)) {
            $name = $this->nullableString($person['fullName'] ?? null)
                ?? $this->nullableString($person['username'] ?? null);

            if ($name !== null) {
                return $name;
            }
        }

        return $this->nullableString($username);
    }

    private function number(mixed $value): ?float
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (float) $value : null;
    }
}
