<?php

namespace App\Integrations\ESB\Clients;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\SimplePurchase;
use App\Domain\Canonical\SimplePurchaseDraft;
use App\Domain\Canonical\SimplePurchaseDraftCost;
use App\Domain\Canonical\SimplePurchaseDraftLine;
use App\Domain\Canonical\SimplePurchasePage;
use App\Domain\Canonical\SimplePurchaseQuery;
use App\Integrations\Contracts\SimplePurchaseSource;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Mappers\SimplePurchaseMapper;

/**
 * Adapter for the ESB Simple Purchase operations: list, view, delete, the
 * authorize/reject decision, and create ([ESB-073]).
 *
 * The adapter only speaks the vendor's contract. What a failed write means
 * for the user lives in the Actions under App\Actions\SimplePurchases.
 */
class SimplePurchaseClient implements SimplePurchaseSource
{
    public const PROVIDER = 'esb';

    /**
     * The Simple Purchase group is documented under the Core base URLs.
     */
    private const FAMILY = EsbFamily::Core;

    private const PATH = '/purchase/simple-purchase';

    /** A number the create answers with; anything else is not trusted. */
    private const NUMBER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    public function __construct(
        private readonly EsbClient $client,
        private readonly SimplePurchaseMapper $mapper,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-simple-purchase/get
     */
    public function listSimplePurchases(SimplePurchaseQuery $query): SimplePurchasePage
    {
        $envelope = $this->client->get(
            self::FAMILY,
            self::PATH,
            $this->toQueryParameters($query),
            operation: 'simple-purchase.list',
        );

        return new SimplePurchasePage(
            simplePurchases: $this->mapper->summariesFromRows($envelope->rows()),
            pagination: $envelope->pagination()?->toCanonical(),
        );
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-simple-purchase-cashPurchaseNum/get
     */
    public function findSimplePurchase(string $number): SimplePurchase
    {
        // The route already restricts the number to a plain document number;
        // encoding it as well means this adapter does not depend on that.
        $envelope = $this->client->get(
            self::FAMILY,
            self::PATH.'/'.rawurlencode($number),
            operation: 'simple-purchase.view',
        );

        return $this->mapper->fromDetail($envelope->resultArray());
    }

    /**
     * Authorize takes no body. Reject requires `{reason}` -- the vendor marks
     * that body as required. EsbClient makes a single attempt for any non-GET.
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-simple-purchase-cashPurchaseNum--authorize/patch
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-simple-purchase-cashPurchaseNum--reject/patch
     */
    public function decideSimplePurchase(string $number, ApprovalDecision $decision, ?string $reason = null): void
    {
        [$segment, $body] = match ($decision) {
            ApprovalDecision::Authorize => ['authorize', []],
            ApprovalDecision::Reject => ['reject', ['reason' => (string) $reason]],
        };

        $this->client->patch(
            self::FAMILY,
            self::PATH.'/'.rawurlencode($number).'/'.$segment,
            $body,
            operation: 'simple-purchase.'.$segment,
        );
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-simple-purchase-cashPurchaseNum/delete
     */
    public function deleteSimplePurchase(string $number): void
    {
        $this->client->delete(
            self::FAMILY,
            self::PATH.'/'.rawurlencode($number),
            operation: 'simple-purchase.delete',
        );
    }

    /**
     * EsbClient makes a single attempt (a write). Always `flagDraft` 1: the
     * vendor's 0 saves and authorizes at once, and the caller decides about
     * authorizing. `mode` is 1 (item details) with lines, else 2 (cost
     * details). The optional values the draft does not have are left out,
     * and so is each row's `ID` (a new row).
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/purchase-simple-purchase/post
     */
    public function createSimplePurchase(SimplePurchaseDraft $draft): ?string
    {
        $optional = static fn (array $values): array => array_filter($values, static fn (mixed $value): bool => $value !== null && $value !== []);

        $envelope = $this->client->post(
            self::FAMILY,
            self::PATH,
            [
                'branchID' => $draft->branchId,
                'locationID' => $draft->locationId,
                'supplierID' => $draft->supplierId,
                'currencyID' => $draft->currencyId,
                'rate' => $draft->rate,
                'cashPurchaseDate' => $draft->date,
                'paymentID' => $draft->paymentId,
                'mode' => $draft->lines !== [] ? 1 : 2,
                'flagDraft' => 1,
                'additionalInfo' => $draft->notes ?? '',
                ...$optional([
                    'simplePurchaseDetails' => array_map(static fn (SimplePurchaseDraftLine $line): array => [
                        'productDetailID' => $line->productDetailId,
                        'qty' => $line->qty,
                        'price' => $line->price,
                        'discount' => $line->discount,
                        'discountPercent' => $line->discountPercent,
                        // The vendor's own capitalisation.
                        'FlagLuxuryItem' => $line->luxuryItem ? 1 : 0,
                        ...$optional([
                            'taxID' => $line->taxId,
                            'taxRate' => $line->taxRate,
                            'vat' => $line->vat,
                            'vatValue' => $line->vatValue,
                            'dppValue' => $line->dppValue,
                            'pricelistPrice' => $line->pricelistPrice,
                            'notes' => $line->notes,
                        ]),
                    ], $draft->lines),
                    'simplePurchaseCosts' => array_map(static fn (SimplePurchaseDraftCost $cost): array => [
                        'coaNo' => $cost->accountNumber,
                        'amount' => $cost->amount,
                        ...$optional(['notes' => $cost->notes]),
                    ], $draft->costs),
                    'coaNo' => $draft->cashAccountNumber,
                    'cashPurchaseDueDate' => $draft->dueDate,
                    'dueDate' => $draft->dueDays,
                    'supplierInvoiceNum' => $draft->supplierInvoiceNumber,
                ]),
            ],
            operation: 'simple-purchase.create',
        );

        $number = $envelope->resultArray()['cashPurchaseNum'] ?? null;

        return is_string($number) && preg_match(self::NUMBER_PATTERN, trim($number)) === 1 ? trim($number) : null;
    }

    /**
     * Translate the canonical filters into the vendor's parameter names.
     *
     * @return array<string, int|string>
     */
    private function toQueryParameters(SimplePurchaseQuery $query): array
    {
        return array_filter([
            'page' => $query->page,
            'limit' => $query->limit,
            'cashPurchaseNum' => $query->number,
            'supplierInvoiceNum' => $query->supplierInvoiceNumber,
            'dateFrom' => $query->dateFrom,
            'dateTo' => $query->dateTo,
            'branchID' => $query->branchId,
            'indexSearch' => $query->search,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
