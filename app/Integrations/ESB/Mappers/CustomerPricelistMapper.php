<?php

namespace App\Integrations\ESB\Mappers;

use App\Domain\Canonical\CustomerPricelist;
use App\Domain\Canonical\CustomerPricelistDraft;
use App\Domain\Canonical\CustomerPricelistEntry;
use App\Domain\Canonical\PricelistDraftLine;
use App\Integrations\ESB\Clients\CustomerPricelistClient;
use App\Integrations\ESB\Mappers\Concerns\ReadsEsbValues;
use App\Integrations\ESB\Mappers\Concerns\WritesEsbDates;

/**
 * Maps ESB Core customer pricelists onto the canonical CustomerPricelist
 * ([ESB-070]).
 */
class CustomerPricelistMapper
{
    use ReadsEsbValues;
    use WritesEsbDates;

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<CustomerPricelistEntry>
     */
    public function entriesFromRows(array $rows): array
    {
        return array_map(fn (array $row): CustomerPricelistEntry => $this->entryFromRow($row), $rows);
    }

    /**
     * @param  array<mixed>  $row
     */
    public function entryFromRow(array $row): CustomerPricelistEntry
    {
        return new CustomerPricelistEntry(
            provider: CustomerPricelistClient::PROVIDER,
            id: $this->nullableId($row['ID'] ?? null),
            customerName: $this->nullableString($row['customerName'] ?? null),
            productCode: $this->nullableString($row['productCode'] ?? null),
            productName: $this->nullableString($row['productName'] ?? null),
            unit: $this->nullableString($row['uomName'] ?? null),
            currencyName: $this->nullableString($row['currencyName'] ?? null),
            price: $this->amount($row['price'] ?? null),
            priceDate: $this->nullableString($row['priceDate'] ?? null),
            expireDate: $this->nullableString($row['expireDate'] ?? null),
        );
    }

    /**
     * The detail result. It carries no id, so the one asked for is used; a
     * result without a product detail is no record.
     *
     * @param  array<mixed>  $result
     */
    public function fromDetail(int $id, array $result): ?CustomerPricelist
    {
        $productDetailId = $this->nullableId($result['productDetailID'] ?? null);

        if ($productDetailId === null) {
            return null;
        }

        return new CustomerPricelist(
            provider: CustomerPricelistClient::PROVIDER,
            id: $id,
            customerId: $this->nullableId($result['customerID'] ?? null),
            customerName: $this->nullableString($result['customerName'] ?? null),
            productDetailId: $productDetailId,
            productName: $this->nullableString($result['productName'] ?? null),
            unit: $this->nullableString($result['uomName'] ?? null),
            currencyId: $this->nullableId($result['currencyID'] ?? null),
            currencyName: $this->nullableString($result['currencyName'] ?? null),
            price: $this->amount($result['price'] ?? null),
            priceDate: $this->nullableString($result['priceDate'] ?? null),
            expireDate: $this->nullableString($result['expireDate'] ?? null),
            createdBy: $this->nullableString($result['createdBy'] ?? null),
            createdAt: $this->nullableString($result['createdDate'] ?? null),
            editedBy: $this->nullableString($result['editedBy'] ?? null),
            editedAt: $this->nullableString($result['editedDate'] ?? null),
        );
    }

    /**
     * The body of POST /customer-pricelist: every line under formDetail.
     *
     * TBD: both dates are sent as RFC3339 (see WritesEsbDates). A bare-date
     * body was refused as "invalid JSON syntax", and so was one with only
     * expireDate as RFC3339 (2026-12-15); the ESB web app's own request for
     * this endpoint has not been seen.
     *
     * @return array<string, mixed>
     */
    public function createRequestFrom(CustomerPricelistDraft $draft): array
    {
        return [
            ...$this->header($draft),
            'priceDate' => $this->rfc3339Date($draft->priceDate),
            'expireDate' => $this->rfc3339Date($draft->expireDate),
            'formDetail' => array_map(
                static fn (PricelistDraftLine $line): array => ['productDetailID' => $line->productDetailId, 'price' => $line->price],
                $draft->lines,
            ),
        ];
    }

    /**
     * The body of PATCH /customer-pricelist/{id}: the draft's one line, flat.
     *
     * @return array<string, mixed>
     */
    public function updateRequestFrom(CustomerPricelistDraft $draft): array
    {
        $line = $draft->lines[0];

        return [
            ...$this->header($draft),
            'productDetailID' => $line->productDetailId,
            'price' => $line->price,
        ];
    }

    /**
     * @return array<string, int|string>
     */
    private function header(CustomerPricelistDraft $draft): array
    {
        return [
            'customerID' => $draft->customerId,
            'currencyID' => $draft->currencyId,
            'priceDate' => $draft->priceDate,
            'expireDate' => $draft->expireDate,
        ];
    }

    /**
     * A price may legitimately be 0, so only non-numbers are none.
     */
    private function amount(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
