<?php

namespace App\Integrations\ESB\Clients;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\Intercash;
use App\Domain\Canonical\IntercashDraft;
use App\Domain\Canonical\IntercashPage;
use App\Domain\Canonical\IntercashQuery;
use App\Integrations\Contracts\IntercashSource;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Mappers\IntercashMapper;

/**
 * Adapter for the ESB Core intercash transfers ([ESB-066]–[ESB-068]).
 * Writes are sent once (EsbClient never retries a non-GET).
 *
 * The gateway sends the amount and the rates as typed; the totals on each
 * side are the ERP's.
 */
class IntercashClient implements IntercashSource
{
    public const PROVIDER = 'esb';

    private const FAMILY = EsbFamily::Core;

    private const PATH = '/intercash';

    public function __construct(
        private readonly EsbClient $client,
        private readonly IntercashMapper $mapper,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/intercash/get
     */
    public function listTransfers(IntercashQuery $query): IntercashPage
    {
        $envelope = $this->client->get(
            self::FAMILY,
            self::PATH,
            array_filter([
                'intercashNum' => $query->number,
                'dateFrom' => $query->dateFrom,
                'dateTo' => $query->dateTo,
                'sourceBranchID' => $query->sourceBranchId,
                'destinationBranchID' => $query->destinationBranchId,
                'statusID' => $query->statusId,
                'page' => $query->page,
                'limit' => $query->limit,
            ], static fn (mixed $value): bool => $value !== null),
            operation: 'intercash.list',
        );

        return new IntercashPage(
            transfers: $this->mapper->summariesFromRows($envelope->rows()),
            pagination: $envelope->pagination()?->toCanonical(),
        );
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/intercash-intercashNum/get
     */
    public function findTransfer(string $number): ?Intercash
    {
        $envelope = $this->client->get(self::FAMILY, $this->path($number), operation: 'intercash.view');

        return $this->mapper->fromDetail($envelope->resultArray());
    }

    /**
     * The vendor's reject takes no reason. Both answer with the detail;
     * the page reads it again anyway.
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/intercash-intercashNum--authorize/patch
     * @see https://developers.esb.co.id/esb-core/#/paths/intercash-intercashNum--reject/patch
     */
    public function decideTransfer(string $number, ApprovalDecision $decision): void
    {
        $segment = $decision === ApprovalDecision::Authorize ? 'authorize' : 'reject';

        $this->client->patch(self::FAMILY, $this->path($number).'/'.$segment, [], operation: 'intercash.'.$segment);
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/intercash-intercashNum/delete
     */
    public function deleteTransfer(string $number): void
    {
        $this->client->delete(self::FAMILY, $this->path($number), operation: 'intercash.delete');
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/intercash/post
     */
    public function createTransfer(IntercashDraft $draft): ?string
    {
        $envelope = $this->client->post(self::FAMILY, self::PATH, $this->body($draft, update: false), operation: 'intercash.create');

        $number = $envelope->resultArray()['intercashNum'] ?? null;

        return is_string($number) && trim($number) !== '' ? trim($number) : null;
    }

    /**
     * The update replaces the transfer: empty notes are sent as "" and
     * other expenses taken away as 0 (TBD with the ESB team).
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/intercash-intercashNum/put
     */
    public function updateTransfer(string $number, IntercashDraft $draft): void
    {
        $this->client->put(self::FAMILY, $this->path($number), $this->body($draft, update: true), operation: 'intercash.update');
    }

    /**
     * Without "existing" the vendor keeps none of the current attachments,
     * so the caller only attaches while there are none.
     *
     * @param  list<array{contents: string, filename: string}>  $files
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/intercash-intercashNum--attachment/patch
     */
    public function attachFiles(string $number, array $files): void
    {
        $this->client->uploadFiles(self::FAMILY, $this->path($number).'/attachment', 'files', $files, method: 'PATCH', operation: 'intercash.attach');
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/intercash-intercashNum--attachment/delete
     */
    public function deleteAttachments(string $number): void
    {
        $this->client->delete(self::FAMILY, $this->path($number).'/attachment', operation: 'intercash.detach');
    }

    /**
     * @return array<string, mixed>
     */
    private function body(IntercashDraft $draft, bool $update): array
    {
        return array_filter([
            'intercashDate' => $draft->date,
            'sourceBranchID' => $draft->sourceBranchId,
            'sourceCoaNo' => $draft->sourceAccount,
            'sourceCurrencyID' => $draft->sourceCurrencyId,
            'sourceRate' => $draft->sourceRate,
            'destinationBranchID' => $draft->destinationBranchId,
            'destinationCoaNo' => $draft->destinationAccount,
            'destinationCurrencyID' => $draft->destinationCurrencyId,
            'destinationRate' => $draft->destinationRate,
            'amount' => $draft->amount,
            'otherExpenses' => $draft->otherExpenses ?? ($update ? 0 : null),
            'otherExpensesCoaNo' => $draft->otherExpensesAccount,
            'additionalInfo' => $draft->notes ?? ($update ? '' : null),
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function path(string $number): string
    {
        return self::PATH.'/'.rawurlencode($number);
    }
}
