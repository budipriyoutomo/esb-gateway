<?php

namespace App\Integrations\ESB\Clients;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\PurchaseInvoice;
use App\Domain\Canonical\PurchaseInvoiceDraft;
use App\Domain\Canonical\PurchaseInvoiceDraftCost;
use App\Domain\Canonical\PurchaseInvoiceDraftLine;
use App\Domain\Canonical\PurchaseInvoicePage;
use App\Domain\Canonical\PurchaseInvoiceQuery;
use App\Integrations\Contracts\PurchaseInvoiceSource;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Mappers\PurchaseInvoiceMapper;

/**
 * Adapter for the ESB Purchase Invoice operations: list, view, delete, the
 * authorize/reject decision, and create ([ESB-072]).
 *
 * The adapter only speaks the vendor's contract. What a failed write means
 * for the user lives in the Actions under App\Actions\PurchaseInvoices.
 */
class PurchaseInvoiceClient implements PurchaseInvoiceSource
{
    public const PROVIDER = 'esb';

    /**
     * The Purchase Invoice group is documented under the Core base URLs.
     */
    private const FAMILY = EsbFamily::Core;

    private const PATH = '/purchase/purchase-invoices';

    /** A number the create answers with; anything else is not trusted. */
    private const NUMBER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    public function __construct(
        private readonly EsbClient $client,
        private readonly PurchaseInvoiceMapper $mapper,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-purchase-invoices/get
     */
    public function listPurchaseInvoices(PurchaseInvoiceQuery $query): PurchaseInvoicePage
    {
        $envelope = $this->client->get(
            self::FAMILY,
            self::PATH,
            $this->toQueryParameters($query),
            operation: 'purchase-invoice.list',
        );

        return new PurchaseInvoicePage(
            purchaseInvoices: $this->mapper->summariesFromRows($envelope->rows()),
            pagination: $envelope->pagination()?->toCanonical(),
        );
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-purchase-invoices-purchaseInvoiceNum/get
     */
    public function findPurchaseInvoice(string $number): PurchaseInvoice
    {
        // The route already restricts the number to a plain document number;
        // encoding it as well means this adapter does not depend on that.
        $envelope = $this->client->get(
            self::FAMILY,
            self::PATH.'/'.rawurlencode($number),
            operation: 'purchase-invoice.view',
        );

        return $this->mapper->fromDetail($envelope->resultArray());
    }

    /**
     * Neither operation takes a body. EsbClient makes a single attempt for
     * any non-GET.
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-purchase-invoices-purchaseInvoiceNum--authorize/patch
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-purchase-invoices-purchaseInvoiceNum--reject/patch
     */
    public function decidePurchaseInvoice(string $number, ApprovalDecision $decision): void
    {
        $segment = match ($decision) {
            ApprovalDecision::Authorize => 'authorize',
            ApprovalDecision::Reject => 'reject',
        };

        $this->client->patch(
            self::FAMILY,
            self::PATH.'/'.rawurlencode($number).'/'.$segment,
            operation: 'purchase-invoice.'.$segment,
        );
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-purchase-invoices-purchaseInvoiceNum/delete
     */
    public function deletePurchaseInvoice(string $number): void
    {
        $this->client->delete(
            self::FAMILY,
            self::PATH.'/'.rawurlencode($number),
            operation: 'purchase-invoice.delete',
        );
    }

    /**
     * EsbClient makes a single attempt (a write). The optional values the
     * draft does not have are left out, and so is each row's `ID` (a new
     * row).
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-purchase-invoices/post
     */
    public function createPurchaseInvoice(PurchaseInvoiceDraft $draft): ?string
    {
        $optional = static fn (array $values): array => array_filter($values, static fn (mixed $value): bool => $value !== null && $value !== []);

        $envelope = $this->client->post(
            self::FAMILY,
            self::PATH,
            [
                'purchaseInvoiceDate' => $draft->date,
                'purchaseInvoiceDueDate' => $draft->dueDate,
                'supplierID' => $draft->supplierId,
                'currencyID' => $draft->currencyId,
                'rate' => $draft->rate,
                'additionalInfo' => $draft->notes ?? '',
                'details' => array_map(static fn (PurchaseInvoiceDraftLine $line): array => [
                    'refNum' => $line->referenceNumber,
                    'productDetailID' => $line->productDetailId,
                    'qty' => $line->qty,
                    'qtyGoods' => $line->qtyGoods,
                    'price' => $line->price,
                    'discount' => $line->discount,
                    'discountPercent' => $line->discountPercent,
                    'flagLuxuryItem' => $line->luxuryItem ? 1 : 0,
                    ...$optional([
                        'taxID' => $line->taxId,
                        'taxRate' => $line->taxRate,
                        'vatValue' => $line->vatValue,
                        'vatTotal' => $line->vatTotal,
                        'poPrice' => $line->poPrice,
                        'poDiscount' => $line->poDiscount,
                    ]),
                ], $draft->lines),
                ...$optional([
                    'costs' => array_map(static fn (PurchaseInvoiceDraftCost $cost): array => [
                        'coaNo' => $cost->accountNumber,
                        'amount' => $cost->amount,
                    ], $draft->costs),
                    'supplierInvoiceNum' => $draft->supplierInvoiceNumber,
                    'vatInvoiceNum' => $draft->taxInvoiceNumber,
                    'dueDay' => $draft->dueDays,
                    'referenceTotal' => $draft->referenceTotal,
                    'costTotal' => $draft->costTotal,
                    'invoiceTotal' => $draft->total,
                ]),
            ],
            operation: 'purchase-invoice.create',
        );

        $number = $envelope->resultArray()['purchaseInvoiceNum'] ?? null;

        return is_string($number) && preg_match(self::NUMBER_PATTERN, trim($number)) === 1 ? trim($number) : null;
    }

    /**
     * Translate the canonical filters into the vendor's parameter names.
     *
     * @return array<string, int|string>
     */
    private function toQueryParameters(PurchaseInvoiceQuery $query): array
    {
        return array_filter([
            'page' => $query->page,
            'limit' => $query->limit,
            'purchaseInvoiceNum' => $query->number,
            'supplierInvoiceNum' => $query->supplierInvoiceNumber,
            'dateFrom' => $query->dateFrom,
            'dateTo' => $query->dateTo,
            // Documented as form style with explode false: one comma-separated value.
            'branchIDs' => $query->branchIds === [] ? null : implode(',', $query->branchIds),
            'indexSearch' => $query->search,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
