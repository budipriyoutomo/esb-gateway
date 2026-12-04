<?php

namespace App\Integrations\ESB\Clients;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\Receipt;
use App\Domain\Canonical\ReceiptDraft;
use App\Domain\Canonical\ReceiptDraftLine;
use App\Domain\Canonical\ReceiptPage;
use App\Domain\Canonical\ReceiptPayment;
use App\Domain\Canonical\ReceiptQuery;
use App\Integrations\Contracts\ReceiptSource;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Mappers\ReceiptMapper;

/**
 * Adapter for the ESB Core receipts ([ESB-062]–[ESB-064]). Writes are sent
 * once (EsbClient never retries a non-GET).
 *
 * The gateway sends no total: grandTotal and the due date are the ERP's.
 */
class ReceiptClient implements ReceiptSource
{
    public const PROVIDER = 'esb';

    private const FAMILY = EsbFamily::Core;

    private const PATH = '/receipt';

    public function __construct(
        private readonly EsbClient $client,
        private readonly ReceiptMapper $mapper,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/receipt/get
     */
    public function listReceipts(ReceiptQuery $query): ReceiptPage
    {
        $envelope = $this->client->get(
            self::FAMILY,
            self::PATH,
            array_filter([
                'receiptNum' => $query->number,
                'dateFrom' => $query->dateFrom,
                'dateTo' => $query->dateTo,
                'branchID' => $query->branchId,
                'customerID' => $query->customerId,
                'paymentID' => $query->paymentId,
                'statusID' => $query->statusId,
                'page' => $query->page,
                'limit' => $query->limit,
            ], static fn (mixed $value): bool => $value !== null),
            operation: 'receipt.list',
        );

        return new ReceiptPage(
            receipts: $this->mapper->summariesFromRows($envelope->rows()),
            pagination: $envelope->pagination()?->toCanonical(),
        );
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/receipt-receiptNum/get
     */
    public function findReceipt(string $number): ?Receipt
    {
        $envelope = $this->client->get(self::FAMILY, $this->path($number), operation: 'receipt.view');

        return $this->mapper->fromDetail($envelope->resultArray(), $number);
    }

    /**
     * The vendor's reject takes an optional reason; an authorization never
     * carries one.
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/receipt-receiptNum--authorize/patch
     * @see https://developers.esb.co.id/esb-core/#/paths/receipt-receiptNum--reject/patch
     */
    public function decideReceipt(string $number, ApprovalDecision $decision, ?string $reason = null): void
    {
        $segment = $decision === ApprovalDecision::Authorize ? 'authorize' : 'reject';

        $this->client->patch(
            self::FAMILY,
            $this->path($number).'/'.$segment,
            $decision === ApprovalDecision::Reject && $reason !== null ? ['reason' => $reason] : [],
            operation: 'receipt.'.$segment,
        );
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/receipt-receiptNum/delete
     */
    public function deleteReceipt(string $number): void
    {
        $this->client->delete(self::FAMILY, $this->path($number), operation: 'receipt.delete');
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/receipt/post
     */
    public function createReceipt(ReceiptDraft $draft): ?string
    {
        $envelope = $this->client->post(self::FAMILY, self::PATH, $this->body($draft, update: false), operation: 'receipt.create');

        $number = $envelope->resultArray()['receiptNum'] ?? null;

        return is_string($number) && trim($number) !== '' ? trim($number) : null;
    }

    /**
     * The vendor's update replaces the receipt and its lines, so texts left
     * empty are sent as "" (cleared).
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/receipt-receiptNum/put
     */
    public function updateReceipt(string $number, ReceiptDraft $draft): void
    {
        $this->client->put(self::FAMILY, $this->path($number), $this->body($draft, update: true), operation: 'receipt.update');
    }

    /**
     * Uploaded with POST (not PATCH, as for disbursements). Without
     * "existing" the vendor keeps none of the current attachments, so the
     * caller only attaches while there are none.
     *
     * @param  list<array{contents: string, filename: string}>  $files
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/receipt-receiptNum--attachment/post
     */
    public function attachFiles(string $number, array $files): void
    {
        $this->client->uploadFiles(self::FAMILY, $this->path($number).'/attachment', 'files', $files, method: 'POST', operation: 'receipt.attach');
    }

    /**
     * Cash takes the cash / bank account (receiptCoa) and never a credit term
     * or reference; credit takes the customer, the credit term and maybe a
     * reference, and never a cash account -- the vendor refuses what "must
     * not be set".
     *
     * @return array<string, mixed>
     */
    private function body(ReceiptDraft $draft, bool $update): array
    {
        // On a create an empty text is left out; on an update "" clears it.
        $text = static fn (?string $value): ?string => $value ?? ($update ? '' : null);
        $cash = $draft->payment === ReceiptPayment::Cash;

        return array_filter([
            'receiptDate' => $draft->date,
            'branchID' => $draft->branchId,
            'currencyID' => $draft->currencyId,
            'rate' => $draft->rate,
            'paymentID' => $draft->payment->value,
            'receiptCoa' => $cash ? $draft->cashAccount : null,
            'customerID' => $draft->customerId,
            'creditTerm' => $cash ? null : $draft->creditTermDays,
            'reference' => $cash ? null : $text($draft->reference),
            'additionalInfo' => $text($draft->notes),
            'receiptDetail' => array_map(static fn (ReceiptDraftLine $line): array => [
                'branchID' => $line->branchId,
                'coaNo' => $line->accountNumber,
                'description' => $line->description,
                'amount' => $line->amount,
            ], $draft->lines),
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function path(string $number): string
    {
        return self::PATH.'/'.rawurlencode($number);
    }
}
