<?php

namespace Tests\Feature\TransactionSync;

use App\Actions\TransactionSync\PullSyncDocuments;
use App\Actions\TransactionSync\PushSyncDocuments;
use App\Actions\TransactionSync\ValidateSyncDocuments;
use App\Models\EsbConnection;
use App\Models\SyncDocument;
use App\Models\SyncRun;
use App\Sync\SyncDocumentStatus;
use App\Sync\SyncDocumentType;
use App\Sync\SyncRunStatus;
use App\Sync\SyncStep;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Fixtures\CoreInventory;
use Tests\TestCase;

/**
 * Item journals, the fifth transaction the sync carries
 * (TODO-sync-transaksi.md Phase 5.1).
 *
 * B1 "match by code": the branch by its code, the location by its name on
 * the matched branch, each line's purpose by its name (purposes have no
 * code) and its product by its code and unit. The journal's lines name the
 * product detail but not the product code, so the code is read from the
 * source product first. The request template a journal was filled from is
 * not carried.
 */
class ItemJournalSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const NUMBER = CoreInventory::IJ;

    /**
     * Per host: branches, locations, purposes, and products, each with its
     * units.
     *
     * @var array<string, array{branches: list<array<string, mixed>>, locations: list<array<string, mixed>>, purposes: list<array<string, mixed>>, products: list<array<string, mixed>>}>
     */
    private array $esb = [];

    /**
     * The source's item journals: details by number.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $journals = [];

    /** @var list<array<string, mixed>> */
    private array $created = [];

    /** @var list<string> */
    private array $authorized = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Queue::fake();

        config()->set('esb.environment', 'staging_int');
        config()->set('esb.auth.mechanism', 'static_token');
        config()->set('esb.auth.static_token', 'token-db1');
        config()->set('esb.retry.base_delay_ms', 0);

        EsbConnection::query()->create([
            'connection' => 'db2',
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => self::TARGET_HOST,
            'auth_mechanism' => 'static_token',
            'credentials' => ['static_token' => 'token-db2'],
            'is_active' => true,
        ]);

        $this->esb[self::SOURCE_HOST] = [
            'branches' => [
                ['branchID' => 3, 'branchName' => 'Outlet Senopati', 'branchCode' => 'SNP'],
                ['branchID' => 5, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG'],
            ],
            'locations' => [
                ['locationID' => 300, 'locationName' => 'Gudang Outlet', 'branchID' => 3, 'flagActive' => 1],
            ],
            'purposes' => [
                ['purposeID' => 2, 'purposeName' => 'Waste', 'purposeCoaNo' => '6101', 'flagActive' => 1],
            ],
            'products' => [
                ['productID' => 50, 'productCode' => 'BB-001', 'productName' => 'Beras Premium', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 501, 'uomName' => 'KG', 'flagActive' => 1],
                ]],
            ],
        ];

        $this->esb[self::TARGET_HOST] = [
            'branches' => [
                ['branchID' => 30, 'branchName' => 'Senopati (DB2)', 'branchCode' => 'snp'],
            ],
            'locations' => [
                ['locationID' => 3000, 'locationName' => 'gudang outlet', 'branchID' => 30, 'flagActive' => 1],
            ],
            'purposes' => [
                ['purposeID' => 21, 'purposeName' => 'Waste Dapur', 'purposeCoaNo' => '6102', 'flagActive' => 1],
                ['purposeID' => 20, 'purposeName' => ' WASTE', 'purposeCoaNo' => '6101', 'flagActive' => 1],
            ],
            'products' => [
                ['productID' => 900, 'productCode' => 'bb-001', 'productName' => 'Beras Premium', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 9001, 'uomName' => 'kg', 'flagActive' => 1],
                ]],
            ],
        ];

        $this->journal();

        $this->fakeEsb();
    }

    private function fakeEsb(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            $host = str_starts_with($url, self::SOURCE_HOST) ? self::SOURCE_HOST
                : (str_starts_with($url, self::TARGET_HOST) ? self::TARGET_HOST : null);

            if ($host === null) {
                throw new RuntimeException('Unexpected host: '.$url);
            }

            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $side = $this->esb[$host];

            if ($request->method() !== 'GET') {
                if ($host !== self::TARGET_HOST) {
                    throw new RuntimeException('Nothing is written to the source: '.$request->method().' '.$url);
                }

                if ($request->method() === 'POST' && str_ends_with($path, '/inventory/item-journal')) {
                    $this->created[] = $request->data();

                    return Http::response(CoreInventory::writeEnvelope(result: ['itemJournalNum' => 'IJ-DB2-0001']));
                }

                if ($request->method() === 'PATCH' && str_ends_with($path, '/authorize')) {
                    $this->authorized[] = basename(dirname($path));

                    return Http::response(CoreInventory::writeEnvelope());
                }

                throw new RuntimeException('Unexpected write: '.$request->method().' '.$url);
            }

            if ($host === self::SOURCE_HOST && str_ends_with($path, '/inventory/item-journal')) {
                $rows = [];

                foreach ($this->journals as $detail) {
                    if (isset($query['branchID']) && (int) $query['branchID'] !== $detail['branchID']) {
                        continue;
                    }

                    $rows[] = CoreInventory::ijRow([
                        'itemJournalNum' => $detail['itemJournalNum'],
                        'branchID' => $detail['branchID'],
                        'branchName' => $detail['branchName'],
                        'statusID' => $detail['statusID'],
                        'statusName' => $detail['statusName'],
                    ]);
                }

                return Http::response(CoreInventory::listResponse($path, $rows, count($rows)));
            }

            if ($host === self::SOURCE_HOST && preg_match('#/inventory/item-journal/([^/]+)$#', $path, $match) === 1) {
                $detail = $this->journals[rawurldecode($match[1])] ?? null;

                if ($detail === null) {
                    throw new RuntimeException('Unknown item journal: '.$path);
                }

                return $this->ok($detail);
            }

            if (str_ends_with($path, '/product/list')) {
                $code = strtoupper((string) ($query['productCode'] ?? ''));

                $rows = array_values(array_map(
                    static fn (array $product): array => array_diff_key($product, ['units' => true]),
                    array_filter($side['products'], static fn (array $product): bool => str_contains(strtoupper($product['productCode']), $code)),
                ));

                return $this->paged($rows);
            }

            if (preg_match('#/product/(\d+)$#', $path, $match) === 1) {
                foreach ($side['products'] as $product) {
                    if ($product['productID'] === (int) $match[1]) {
                        return $this->ok([...array_diff_key($product, ['units' => true]), 'productDetails' => $product['units']]);
                    }
                }

                return Http::response(CoreInventory::writeEnvelope('EC03100004', 'Data not found', 'error'), 404);
            }

            if (str_ends_with($path, '/purpose')) {
                return $this->paged($side['purposes']);
            }

            return $this->ok(match (true) {
                str_ends_with($path, '/branch') => $side['branches'],
                str_ends_with($path, '/location/list') => $side['locations'],
                default => throw new RuntimeException('Unexpected path: '.$path),
            });
        });
    }

    private function ok(mixed $result): PromiseInterface
    {
        return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $result, 'errors' => null]);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function paged(array $rows): PromiseInterface
    {
        return $this->ok(['count' => count($rows), 'data' => $rows, 'limit' => 50, 'next' => '', 'page' => 1, 'prev' => '']);
    }

    /**
     * A journal at Outlet Senopati (location Gudang Outlet) taking 3 KG of
     * BB-001 out as waste, unless the overrides say otherwise.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function journal(array $overrides = [], string $number = self::NUMBER): void
    {
        $this->journals[$number] = CoreInventory::ijDetail([
            'itemJournalNum' => $number,
            'statusID' => 1,
            'statusName' => 'New',
            ...$overrides,
        ])['result'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function firstLine(array $overrides): void
    {
        $detail = $this->journals[self::NUMBER];
        $detail['itemJournalDetails'][0] = [...$detail['itemJournalDetails'][0], ...$overrides];
        $this->journals[self::NUMBER] = $detail;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function sync(SyncStep $step, array $filters = []): SyncRun
    {
        $run = SyncRun::query()->create([
            'step' => $step,
            'document_type' => SyncDocumentType::ItemJournal,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'filters' => $filters,
            'status' => SyncRunStatus::Running,
            'started_at' => now(),
        ]);

        match ($step) {
            SyncStep::Pull => app(PullSyncDocuments::class)->handle($run),
            SyncStep::Validate => app(ValidateSyncDocuments::class)->handle($run),
            SyncStep::Push => app(PushSyncDocuments::class)->handle($run),
        };

        return $run->refresh();
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function pull(array $branchIds = []): SyncRun
    {
        return $this->sync(SyncStep::Pull, ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_ids' => $branchIds]);
    }

    private function pullAndValidate(): SyncDocument
    {
        $this->pull();
        $this->sync(SyncStep::Validate);

        return SyncDocument::query()->where('source_number', self::NUMBER)->sole();
    }

    // ---------------------------------------------------------------- pull

    #[Test]
    public function an_item_journal_is_pulled_for_the_period_with_its_branch_and_status(): void
    {
        $this->journal(['statusID' => 38, 'statusName' => 'Waiting For Approval']);

        $run = $this->pull();
        $document = SyncDocument::query()->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentType::ItemJournal, $document->document_type);
        $this->assertSame('2026-03-23', $document->source_date?->toDateString());
        $this->assertSame(3, $document->source_branch_id);
        $this->assertSame('Outlet Senopati', $document->source_branch_name);
        $this->assertSame('Waiting For Approval', $document->source_status_name);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/inventory/item-journal?')
            && str_contains($request->url(), 'dateFrom=2026-03-01')
            && str_contains($request->url(), 'dateTo=2026-03-31'));
    }

    #[Test]
    public function a_pull_for_branches_asks_the_source_for_each_branch(): void
    {
        $this->journal(['branchID' => 5, 'branchName' => 'Outlet Kemang'], 'IJ202603230002');

        $this->pull([5]);

        $document = SyncDocument::query()->sole();
        $this->assertSame('IJ202603230002', $document->source_number);
        $this->assertSame(5, $document->source_branch_id);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/inventory/item-journal?')
            && str_contains($request->url(), 'branchID=5'));
    }

    #[Test]
    public function the_status_is_not_a_change_but_a_cost_or_a_purpose_is(): void
    {
        $this->pull();
        $hash = SyncDocument::query()->sole()->payload_hash;

        $this->journal(['statusID' => 3, 'statusName' => 'Authorized', 'authorizedBy' => 'budi']);
        $run = $this->pull();

        $this->assertSame(1, $run->counts['unchanged'] ?? null);
        $this->assertSame($hash, SyncDocument::query()->sole()->payload_hash);

        $this->firstLine(['hpp' => 12500]);
        $this->pull();
        $costHash = SyncDocument::query()->sole()->payload_hash;
        $this->assertNotSame($hash, $costHash);

        $this->firstLine(['purposeID' => 4, 'purposeName' => 'Sample']);
        $this->pull();
        $this->assertNotSame($costHash, SyncDocument::query()->sole()->payload_hash);
    }

    // ------------------------------------------------------------ validate

    #[Test]
    public function an_item_journal_whose_references_all_match_is_ready_with_a_draft_in_target_ids(): void
    {
        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            'date' => '2026-03-23',
            'branchId' => 30,
            'locationId' => 3000,
            'destinationBranchId' => null,
            'destinationLocationId' => null,
            'notes' => 'Waste [SYNC default: '.self::NUMBER.']',
            'lines' => [
                ['productDetailId' => 9001, 'qty' => -3, 'requestQty' => null, 'purposeId' => 20, 'cost' => 12000, 'notes' => null, 'productId' => null],
            ],
        ], $document->resolved_payload);
    }

    #[Test]
    public function a_line_that_names_its_product_code_is_matched_without_reading_the_source_product(): void
    {
        $this->firstLine(['productCode' => 'BB-001', 'productID' => 0]);

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), self::SOURCE_HOST.'/product/'));
    }

    #[Test]
    public function a_line_without_a_purpose_or_a_cost_is_ready_without_them(): void
    {
        $this->firstLine(['purposeID' => 0, 'purposeName' => '', 'hpp' => null, 'qty' => 4]);

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame(
            [['productDetailId' => 9001, 'qty' => 4, 'requestQty' => null, 'purposeId' => null, 'cost' => null, 'notes' => null, 'productId' => null]],
            $document->resolved_payload['lines'],
        );
    }

    #[Test]
    public function a_purpose_the_target_does_not_have_blocks_the_journal(): void
    {
        $this->esb[self::TARGET_HOST]['purposes'] = [
            ['purposeID' => 21, 'purposeName' => 'Waste Dapur', 'purposeCoaNo' => '6101', 'flagActive' => 1],
        ];

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Blocked, $document->status);
        $this->assertSame(['Line 1: purpose "Waste": db2 has no active purpose with this name.'], $document->block_reasons);
    }

    #[Test]
    public function a_location_the_target_branch_does_not_have_blocks_the_journal(): void
    {
        $this->esb[self::TARGET_HOST]['locations'] = [];

        $document = $this->pullAndValidate();

        $this->assertSame(['Location "Gudang Outlet": db2 has no active location with this name for branch SNP.'], $document->block_reasons);
    }

    #[Test]
    public function a_journal_without_a_location_is_blocked(): void
    {
        $this->journal(['locationID' => 0, 'locationName' => '']);

        $document = $this->pullAndValidate();

        $this->assertSame(['The document has no location.'], $document->block_reasons);
    }

    #[Test]
    public function a_product_the_source_no_longer_has_blocks_the_journal(): void
    {
        $this->esb[self::SOURCE_HOST]['products'] = [];

        $document = $this->pullAndValidate();

        $this->assertSame(
            ['Line 1: product detail #501 (Beras Premium) cannot be found at default, so its code is not known.'],
            $document->block_reasons,
        );
    }

    #[Test]
    public function a_unit_the_target_product_does_not_have_blocks_the_journal(): void
    {
        $this->firstLine(['uomName' => 'SAK']);

        $document = $this->pullAndValidate();

        $this->assertSame(['Line 1: product BB-001 has no unit "SAK" in db2 (it has: kg).'], $document->block_reasons);
    }

    #[Test]
    public function a_negative_cost_or_the_same_product_twice_is_blocked(): void
    {
        $detail = $this->journals[self::NUMBER];
        $detail['itemJournalDetails'][] = [...$detail['itemJournalDetails'][0], 'hpp' => -1];
        $this->journals[self::NUMBER] = $detail;

        $document = $this->pullAndValidate();

        $this->assertSame([
            'Line 2: the cost cannot be negative.',
            'Line 2: product BB-001 (KG) is already on line 1.',
        ], $document->block_reasons);
    }

    #[Test]
    public function a_journal_dated_in_the_future_is_blocked(): void
    {
        $this->travelTo('2026-03-22 10:00:00');

        $document = $this->pullAndValidate();

        $this->assertSame(['The date is in the future.'], $document->block_reasons);
    }

    #[Test]
    public function only_get_requests_are_made_while_validating_and_db2_is_read_with_its_own_token(): void
    {
        $this->pullAndValidate();

        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::TARGET_HOST.'/purpose')
            && $request->hasHeader('Authorization', 'Bearer token-db2'));
    }

    // ---------------------------------------------------------------- push

    #[Test]
    public function a_ready_journal_is_created_on_the_target_with_target_ids_and_no_template(): void
    {
        $this->journal(['requestTemplateID' => 7, 'requestTemplateName' => 'Waste harian']);
        $this->pullAndValidate();

        $run = $this->sync(SyncStep::Push);
        $document = SyncDocument::query()->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentStatus::Synced, $document->status);
        $this->assertSame('IJ-DB2-0001', $document->target_number);
        $this->assertSame([], $this->authorized);

        $this->assertSame([[
            'itemJournalDate' => '2026-03-23',
            'branchID' => 30,
            'locationID' => 3000,
            'additionalInfo' => 'Waste [SYNC default: '.self::NUMBER.']',
            'itemJournalDetails' => [
                ['productDetailID' => 9001, 'qty' => -3, 'purposeID' => 20, 'hpp' => 12000],
            ],
        ]], $this->created);
    }

    #[Test]
    public function a_journal_authorized_or_waiting_for_approval_at_the_source_is_authorized_on_the_target(): void
    {
        $this->journal(['statusID' => 38, 'statusName' => 'Waiting For Approval']);
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $this->assertSame(SyncDocumentStatus::Approved, SyncDocument::query()->sole()->status);
        $this->assertSame(['IJ-DB2-0001'], $this->authorized);
    }
}
