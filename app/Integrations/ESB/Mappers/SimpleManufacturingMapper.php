<?php

namespace App\Integrations\ESB\Mappers;

use App\Domain\Canonical\SimpleManufacturing;
use App\Domain\Canonical\SimpleManufacturingItem;
use App\Domain\Canonical\SimpleManufacturingSummary;
use App\Integrations\ESB\Clients\SimpleManufacturingClient;
use App\Integrations\ESB\Mappers\Concerns\ReadsEsbValues;

/**
 * The ESB Core simple manufacturing reads onto the canonical shape
 * ([ESB-054]). The vendor's examples are zero-valued, so 0 / "" ids and
 * texts are "none". Quantities and HPP are kept as sent, 0 included; a
 * non-number is unknown.
 */
class SimpleManufacturingMapper
{
    use ReadsEsbValues;

    /**
     * @param  array<mixed>  $rows
     * @return list<SimpleManufacturingSummary>
     */
    public function summariesFromRows(array $rows): array
    {
        $entries = [];

        foreach ($rows as $row) {
            $entry = is_array($row) ? $this->summaryFromRow($row) : null;

            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * A list row, or null when it carries no number.
     *
     * @param  array<mixed>  $row
     */
    public function summaryFromRow(array $row): ?SimpleManufacturingSummary
    {
        $number = $this->nullableString($row['simpleManufacturingNum'] ?? null);

        if ($number === null) {
            return null;
        }

        return new SimpleManufacturingSummary(
            provider: SimpleManufacturingClient::PROVIDER,
            number: $number,
            date: $this->nullableString($row['simpleManufacturingDate'] ?? null),
            bomId: $this->nullableId($row['bomID'] ?? null),
            bomCode: $this->nullableString($row['bomCode'] ?? null),
            bomName: $this->nullableString($row['bomName'] ?? null),
            typeId: $this->nullableId($row['bomTypeID'] ?? null),
            typeName: $this->nullableString($row['bomTypeName'] ?? null),
            branchId: $this->nullableId($row['branchID'] ?? null),
            branchName: $this->nullableString($row['branchName'] ?? null),
            qty: $this->number($row['manufacturingQty'] ?? null),
            statusId: $this->nullableId($row['statusID'] ?? null),
            statusName: $this->nullableString($row['statusName'] ?? null),
        );
    }

    /**
     * The detail result, or null when it carries no number.
     *
     * @param  array<mixed>  $r
     */
    public function fromDetail(array $r): ?SimpleManufacturing
    {
        $number = $this->nullableString($r['simpleManufacturingNum'] ?? null);

        if ($number === null) {
            return null;
        }

        return new SimpleManufacturing(
            provider: SimpleManufacturingClient::PROVIDER,
            number: $number,
            date: $this->nullableString($r['simpleManufacturingDate'] ?? null),
            notes: $this->nullableString($r['additionalInfo'] ?? null),
            typeId: $this->nullableId($r['bomTypeID'] ?? null),
            typeName: $this->nullableString($r['bomTypeName'] ?? null),
            bomId: $this->nullableId($r['bomID'] ?? null),
            bomCode: $this->nullableString($r['bomCode'] ?? null),
            bomName: $this->nullableString($r['bomName'] ?? null),
            productCode: $this->nullableString($r['productCode'] ?? null),
            productName: $this->nullableString($r['productName'] ?? null),
            uomName: $this->nullableString($r['uomName'] ?? null),
            qty: $this->number($r['manufacturingQty'] ?? null),
            branchId: $this->nullableId($r['branchID'] ?? null),
            branchName: $this->nullableString($r['branchName'] ?? null),
            originLocationId: $this->nullableId($r['originLocationID'] ?? null),
            originLocationName: $this->nullableString($r['originLocationName'] ?? null),
            destinationLocationId: $this->nullableId($r['destinationLocationID'] ?? null),
            destinationLocationName: $this->nullableString($r['destinationLocationName'] ?? null),
            statusId: $this->nullableId($r['statusID'] ?? null),
            statusName: $this->nullableString($r['statusName'] ?? null),
            materials: $this->items($r['simpleManufacturingMaterials'] ?? null),
            results: $this->items($r['simpleManufacturingResults'] ?? null),
            createdBy: $this->person($r['creatorFullName'] ?? null, $r['createdBy'] ?? null),
            createdAt: $this->nullableString($r['createdDate'] ?? null),
            editedBy: $this->person($r['editorFullName'] ?? null, $r['editedBy'] ?? null),
            editedAt: $this->nullableString($r['editedDate'] ?? null),
            authorizedBy: $this->person($r['authorizerFullName'] ?? null, $r['authorizedBy'] ?? null),
            authorizedAt: $this->nullableString($r['authorizedDate'] ?? null),
        );
    }

    /**
     * The stock check result: true when the entry's stock has been used,
     * null when the ERP does not say.
     *
     * @param  array<mixed>  $result
     */
    public function stockUsedFrom(array $result): ?bool
    {
        return $this->flag($result['isStockHasBeenUsed'] ?? null);
    }

    /**
     * Material or result rows. The vendor uses one shape for both; fields
     * a list lacks come out null.
     *
     * @return list<SimpleManufacturingItem>
     */
    private function items(mixed $rows): array
    {
        $items = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $items[] = new SimpleManufacturingItem(
                id: $this->nullableId($row['ID'] ?? null),
                productDetailId: $this->nullableId($row['productDetailID'] ?? null),
                productCode: $this->nullableString($row['productCode'] ?? null),
                productName: $this->nullableString($row['productName'] ?? null),
                uomName: $this->nullableString($row['uomName'] ?? null),
                formulaQty: $this->number($row['formulaQty'] ?? null),
                qty: $this->number($row['qty'] ?? null),
                stockQty: $this->number($row['stockQty'] ?? null),
                hpp: $this->number($row['hpp'] ?? null),
                expiredDate: $this->nullableString($row['expiredDate'] ?? null),
                weightFactor: $this->number($row['weightFactor'] ?? null),
                actualTotalQty: $this->number($row['actualTotalQty'] ?? null),
            );
        }

        return $items;
    }

    /**
     * The full name, or the username when the ERP gives no full name.
     */
    private function person(mixed $fullName, mixed $username): ?string
    {
        return $this->nullableString($fullName) ?? $this->nullableString($username);
    }

    private function number(mixed $value): ?float
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (float) $value : null;
    }
}
