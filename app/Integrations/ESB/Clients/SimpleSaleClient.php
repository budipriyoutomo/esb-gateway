<?php

namespace App\Integrations\ESB\Clients;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\SimpleSale;
use App\Domain\Canonical\SimpleSaleDraft;
use App\Domain\Canonical\SimpleSaleDraftCost;
use App\Domain\Canonical\SimpleSaleDraftLine;
use App\Domain\Canonical\SimpleSalePage;
use App\Domain\Canonical\SimpleSalePayment;
use App\Domain\Canonical\SimpleSaleQuery;
use App\Integrations\Contracts\SimpleSaleSource;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Mappers\SimpleSaleMapper;

/**
 * Adapter for the ESB Core simple product sales ([ESB-058]–[ESB-060]).
 * Writes are sent once (EsbClient never retries a non-GET).
 *
 * The gateway sends no line total, tax amount or tax rate: the vendor marks
 * them optional and the ERP is the authority on totals and taxes.
 */
class SimpleSaleClient implements SimpleSaleSource
{
    public const PROVIDER = 'esb';

    private const FAMILY = EsbFamily::Core;

    private const PATH = '/sales/simple-product-sales';

    public function __construct(
        private readonly EsbClient $client,
        private readonly SimpleSaleMapper $mapper,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/sales-simple-product-sales/get
     */
    public function listSales(SimpleSaleQuery $query): SimpleSalePage
    {
        $envelope = $this->client->get(
            self::FAMILY,
            self::PATH,
            self::optional([
                'simpleProductSalesNum' => $query->number,
                'dateFrom' => $query->dateFrom,
                'dateTo' => $query->dateTo,
                'branchID' => $query->branchId,
                'customerID' => $query->customerId,
                'paymentID' => $query->paymentId,
                'vatInvoiceNum' => $query->vatInvoiceNumber,
                'statusID' => $query->statusId,
                'page' => $query->page,
                'limit' => $query->limit,
            ]),
            operation: 'simple-sale.list',
        );

        return new SimpleSalePage(
            sales: $this->mapper->summariesFromRows($envelope->rows()),
            pagination: $envelope->pagination()?->toCanonical(),
        );
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/sales-simple-product-sales-simpleProductSalesNum/get
     */
    public function findSale(string $number): ?SimpleSale
    {
        $envelope = $this->client->get(self::FAMILY, $this->path($number), operation: 'simple-sale.view');

        return $this->mapper->fromDetail($envelope->resultArray());
    }

    /**
     * The vendor's reject takes no reason.
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/sales-simple-product-sales-simpleProductSalesNum--authorize/patch
     * @see https://developers.esb.co.id/esb-core/#/paths/sales-simple-product-sales-simpleProductSalesNum--reject/patch
     */
    public function decideSale(string $number, ApprovalDecision $decision): void
    {
        $segment = $decision === ApprovalDecision::Authorize ? 'authorize' : 'reject';

        $this->client->patch(self::FAMILY, $this->path($number).'/'.$segment, [], operation: 'simple-sale.'.$segment);
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/sales-simple-product-sales-simpleProductSalesNum/delete
     */
    public function deleteSale(string $number): void
    {
        $this->client->delete(self::FAMILY, $this->path($number), operation: 'simple-sale.delete');
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/sales-simple-product-sales/post
     */
    public function createSale(SimpleSaleDraft $draft): ?string
    {
        $envelope = $this->client->post(self::FAMILY, self::PATH, $this->body($draft, update: false), operation: 'simple-sale.create');

        $number = $envelope->resultArray()['simpleProductSalesNum'] ?? null;

        return is_string($number) && trim($number) !== '' ? trim($number) : null;
    }

    /**
     * The vendor's update replaces the header and items, so texts left empty
     * are sent as "" (cleared) and the sale's own VAT facility data is sent
     * back.
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/sales-simple-product-sales-simpleProductSalesNum/put
     */
    public function updateSale(string $number, SimpleSaleDraft $draft): void
    {
        $this->client->put(
            self::FAMILY,
            $this->path($number),
            [...$this->body($draft, update: true), 'simpleProductSalesNum' => $number, ...$this->vat($draft)],
            operation: 'simple-sale.update',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function body(SimpleSaleDraft $draft, bool $update): array
    {
        // On a create an empty text is left out; on an update "" clears it.
        $text = static fn (?string $value): ?string => $value ?? ($update ? '' : null);

        return [
            'simpleProductSalesDate' => $draft->date,
            'productSalesTypeID' => $draft->type->value,
            'branchID' => $draft->branchId,
            'locationID' => $draft->locationId,
            'customerID' => $draft->customerId,
            ...self::optional([
                'customerBranchID' => $draft->customerBranchId,
                'salesRepID' => $draft->salesRepId,
            ]),
            'paymentID' => $draft->payment->value,
            ...self::optional([
                // "Required when paymentID = 1"; meaningless otherwise.
                'coaNo' => $draft->payment === SimpleSalePayment::Cash ? $draft->cashAccount : null,
                'dueDate' => $draft->dueDays,
            ]),
            'currencyID' => $draft->currencyId,
            'rate' => $draft->rate,
            ...self::optional([
                'customerAddress' => $text($draft->customerAddress),
                'vatInvoiceNum' => $text($draft->vatInvoiceNumber),
                'externalSalesNumber' => $text($draft->externalNumber),
                'footNote' => $text($draft->footNote),
                'additionalInfo' => $text($draft->notes),
            ]),
            'simpleProductSalesDetails' => array_map(static fn (SimpleSaleDraftLine $line): array => [
                ...self::optional(['ID' => $line->id]),
                'productDetailID' => $line->productDetailId,
                'qty' => $line->qty,
                'price' => $line->price,
                ...self::optional([
                    'discount' => $line->discount,
                    'discountPercent' => $line->discountPercent,
                    'taxID' => $line->taxId,
                ]),
                'flagLuxuryItem' => $line->luxury ? 1 : 0,
                ...self::optional(['notes' => $line->notes]),
            ], $draft->lines),
            'simpleProductSalesCosts' => array_map(static fn (SimpleSaleDraftCost $cost): array => [
                ...self::optional(['ID' => $cost->id]),
                'coaNo' => $cost->accountNumber,
                'amount' => $cost->amount,
                'notes' => $cost->notes,
            ], $draft->costs),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function vat(SimpleSaleDraft $draft): array
    {
        if ($draft->vat === null) {
            return [];
        }

        return ['simpleProductSalesVat' => [
            'statusCode' => $draft->vat->statusCode,
            'transactionTypeCode' => $draft->vat->transactionTypeCode,
            ...self::optional([
                'additionalInfoID' => $draft->vat->additionalInfoId,
                'facilityStampID' => $draft->vat->facilityStampId,
            ]),
        ]];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function optional(array $values): array
    {
        return array_filter($values, static fn (mixed $value): bool => $value !== null);
    }

    private function path(string $number): string
    {
        return self::PATH.'/'.rawurlencode($number);
    }
}
