<?php

namespace App\Integrations\ESB\Clients;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\SimpleManufacturing;
use App\Domain\Canonical\SimpleManufacturingCosting;
use App\Domain\Canonical\SimpleManufacturingDraft;
use App\Domain\Canonical\SimpleManufacturingDraftItem;
use App\Domain\Canonical\SimpleManufacturingPage;
use App\Domain\Canonical\SimpleManufacturingQuery;
use App\Domain\Canonical\SimpleManufacturingType;
use App\Integrations\Contracts\SimpleManufacturingSource;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Mappers\SimpleManufacturingMapper;

/**
 * Adapter for the ESB Core simple manufacturing entries ([ESB-054]–
 * [ESB-056]). Writes are sent once (EsbClient never retries a non-GET).
 *
 * The create / update path and body depend on the type (assembly /
 * disassembly) and on the costing variant the ERP company accepts
 * (standard / actual): four shapes, each the vendor's own.
 */
class SimpleManufacturingClient implements SimpleManufacturingSource
{
    public const PROVIDER = 'esb';

    private const FAMILY = EsbFamily::Core;

    private const PATH = '/production/simple-manufacturing';

    public function __construct(
        private readonly EsbClient $client,
        private readonly SimpleManufacturingMapper $mapper,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing/get
     */
    public function listEntries(SimpleManufacturingQuery $query): SimpleManufacturingPage
    {
        $envelope = $this->client->get(
            self::FAMILY,
            self::PATH,
            array_filter([
                'simpleManufacturingNum' => $query->number,
                'dateFrom' => $query->dateFrom,
                'dateTo' => $query->dateTo,
                'branchID' => $query->branchId,
                'bomTypeID' => $query->typeId,
                'bomName' => $query->bomName,
                'statusID' => $query->statusId,
                'page' => $query->page,
                'limit' => $query->limit,
            ], static fn (mixed $value): bool => $value !== null),
            operation: 'simple-manufacturing.list',
        );

        return new SimpleManufacturingPage(
            entries: $this->mapper->summariesFromRows($envelope->rows()),
            pagination: $envelope->pagination()?->toCanonical(),
        );
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-simpleManufacturingNum/get
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-stock-check-simpleManufacturingNum/get
     */
    public function findEntry(string $number): ?SimpleManufacturing
    {
        $envelope = $this->client->get(self::FAMILY, $this->path($number), operation: 'simple-manufacturing.view');
        $entry = $this->mapper->fromDetail($envelope->resultArray());

        if ($entry === null) {
            return null;
        }

        try {
            $check = $this->client->get(self::FAMILY, self::PATH.'/stock-check/'.rawurlencode($number), operation: 'simple-manufacturing.stock-check');
        } catch (EsbException) {
            // Supplementary: the entry itself was read.
            return $entry;
        }

        return $entry->withStockUsed($this->mapper->stockUsedFrom($check->resultArray()));
    }

    /**
     * The vendor's reject takes no reason.
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-simpleManufacturingNum--authorize/patch
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-simpleManufacturingNum--reject/patch
     */
    public function decideEntry(string $number, ApprovalDecision $decision): void
    {
        $segment = $decision === ApprovalDecision::Authorize ? 'authorize' : 'reject';

        $this->client->patch(self::FAMILY, $this->path($number).'/'.$segment, [], operation: 'simple-manufacturing.'.$segment);
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-simpleManufacturingNum/delete
     */
    public function deleteEntry(string $number): void
    {
        $this->client->delete(self::FAMILY, $this->path($number), operation: 'simple-manufacturing.delete');
    }

    /**
     * One detail per create, so the number answered is the entry made.
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-assembly/post
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-assembly-actual/post
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-disassembly/post
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-disassembly-actual/post
     */
    public function createEntry(SimpleManufacturingDraft $draft): ?string
    {
        $envelope = $this->client->post(
            self::FAMILY,
            $this->variantPath($draft),
            [...$this->head($draft), 'simpleManufacturingDetails' => [$this->createDetail($draft)]],
            operation: 'simple-manufacturing.create',
        );

        $number = $envelope->resultArray()['simpleManufacturingNum'] ?? null;

        return is_string($number) && trim($number) !== '' ? trim($number) : null;
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-assembly-simpleManufacturingNum/put
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-assembly-actual-simpleManufacturingNum/put
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-disassembly-simpleManufacturingNum/put
     * @see https://developers.esb.co.id/esb-core/#/paths/production-simple-manufacturing-disassembly-actual-simpleManufacturingNum/put
     */
    public function updateEntry(string $number, SimpleManufacturingDraft $draft): void
    {
        $this->client->put(
            self::FAMILY,
            $this->variantPath($draft).'/'.rawurlencode($number),
            [
                ...$this->head($draft),
                'simpleManufacturingNum' => $number,
                'bomID' => $draft->bomId,
                'manufacturingQty' => $draft->qty,
                // "" clears the notes on an edit.
                'additionalInfo' => $draft->notes ?? '',
                ...$this->updateLines($draft),
            ],
            operation: 'simple-manufacturing.update',
        );
    }

    private function variantPath(SimpleManufacturingDraft $draft): string
    {
        return self::PATH.'/'.$draft->type->segment().($draft->costing === SimpleManufacturingCosting::Actual ? '-actual' : '');
    }

    /**
     * @return array<string, mixed>
     */
    private function head(SimpleManufacturingDraft $draft): array
    {
        return [
            'branchID' => $draft->branchId,
            'originLocationID' => $draft->originLocationId,
            'destinationLocationID' => $draft->destinationLocationId,
            'simpleManufacturingDate' => $draft->date,
        ];
    }

    /**
     * The one simpleManufacturingDetails[] row of a create.
     *
     * @return array<string, mixed>
     */
    private function createDetail(SimpleManufacturingDraft $draft): array
    {
        $actual = $draft->costing === SimpleManufacturingCosting::Actual;

        if ($draft->type === SimpleManufacturingType::Assembly) {
            $output = $draft->outputs[0];

            return $actual
                ? [
                    'bomID' => $draft->bomId,
                    'productDetailID' => $output->productDetailId,
                    'manufacturingQty' => $draft->qty,
                    'resultQty' => $output->qty,
                    ...self::optional(['expiredDate' => $output->expiredDate, 'notes' => $draft->notes]),
                    'simpleManufacturingMaterials' => $this->materials($draft, withIds: false),
                ]
                : [
                    'bomID' => $draft->bomId,
                    'productDetailID' => $output->productDetailId,
                    'qty' => $draft->qty,
                    ...self::optional(['expiredDate' => $output->expiredDate, 'additionalInfo' => $draft->notes]),
                ];
        }

        return [
            'bomID' => $draft->bomId,
            'productionOrderQty' => $draft->qty,
            ...self::optional(['notes' => $draft->notes]),
            'simpleManufacturingResults' => $this->disassemblyResults($draft, withIds: false),
        ];
    }

    /**
     * The material / result lists of an update.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function updateLines(SimpleManufacturingDraft $draft): array
    {
        if ($draft->type === SimpleManufacturingType::Disassembly) {
            // The standard variant's schema takes no row id.
            return ['simpleManufacturingResults' => $this->disassemblyResults($draft, withIds: $draft->costing === SimpleManufacturingCosting::Actual)];
        }

        $actual = $draft->costing === SimpleManufacturingCosting::Actual;
        $results = array_map(static fn (SimpleManufacturingDraftItem $output): array => [
            ...self::optional(['ID' => $output->id]),
            'productDetailID' => $output->productDetailId,
            ...($actual ? ['resultQty' => $output->qty] : []),
            ...self::optional(['expiredDate' => $output->expiredDate]),
        ], $draft->outputs);

        return $actual
            ? ['simpleManufacturingMaterials' => $this->materials($draft, withIds: true), 'simpleManufacturingResults' => $results]
            : ['simpleManufacturingResults' => $results];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function materials(SimpleManufacturingDraft $draft, bool $withIds): array
    {
        return array_map(static fn (SimpleManufacturingDraftItem $material): array => [
            ...($withIds ? self::optional(['ID' => $material->id]) : []),
            'productDetailID' => $material->productDetailId,
            ...self::optional(['totalQty' => $material->qty]),
        ], $draft->materials);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function disassemblyResults(SimpleManufacturingDraft $draft, bool $withIds): array
    {
        $actual = $draft->costing === SimpleManufacturingCosting::Actual;

        return array_map(static fn (SimpleManufacturingDraftItem $result): array => [
            ...($withIds ? self::optional(['ID' => $result->id]) : []),
            'productDetailID' => $result->productDetailId,
            ...self::optional(['expiredDate' => $result->expiredDate]),
            ...($actual ? [...self::optional(['totalQty' => $result->qty]), 'weightFactor' => $result->weightFactor] : []),
        ], $draft->outputs);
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
