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
 * Simple transfers, the sixth transaction the sync carries
 * (TODO-sync-transaksi.md Phase 5.1).
 *
 * B1 "match by code": the origin and destination branches by their code,
 * each location by its name on its matched branch, each line's product by
 * its code and unit. The lines name the product detail but neither the
 * product nor its code, so the code is read from the source's transfer
 * products for the origin branch. The list takes no branch, so a pull for
 * branches keeps the rows by the source's own branch names. Assets, cost
 * centers and projects are not synced.
 */
class SimpleTransferSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const NUMBER = CoreInventory::ST;

    /**
     * Per host: branches, locations, transfer products (source, by branch)
     * and products with their units (target).
     *
     * @var array<string, array{branches: list<array<string, mixed>>, locations: list<array<string, mixed>>, transfer: array<int, list<array<string, mixed>>>, products: list<array<string, mixed>>}>
     */
    private array $esb = [];

    /**
     * The source's simple transfers: details by number.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $transfers = [];

    /**
     * List rows of other transfers, listed before the stored ones.
     *
     * @var list<array<string, mixed>>
     */
    private array $listedFirst = [];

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
                ['locationID' => 301, 'locationName' => 'Dapur', 'branchID' => 3, 'flagActive' => 1],
            ],
            'transfer' => [
                3 => [
                    ['productDetailID' => 502, 'productID' => 51, 'productCode' => 'GL-001', 'productName' => 'Gula', 'uomName' => 'KG'],
                    ['productDetailID' => 501, 'productID' => 50, 'productCode' => 'BB-001', 'productName' => 'Beras Premium', 'uomName' => 'KG'],
                ],
            ],
            'products' => [],
        ];

        $this->esb[self::TARGET_HOST] = [
            'branches' => [
                ['branchID' => 30, 'branchName' => 'Senopati (DB2)', 'branchCode' => 'SNP'],
            ],
            'locations' => [
                ['locationID' => 3000, 'locationName' => 'Gudang Outlet', 'branchID' => 30, 'flagActive' => 1],
                ['locationID' => 3001, 'locationName' => 'DAPUR', 'branchID' => 30, 'flagActive' => 1],
            ],
            'transfer' => [],
            'products' => [
                ['productID' => 900, 'productCode' => 'BB-001', 'productName' => 'Beras Premium', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 9001, 'uomName' => 'KG', 'flagActive' => 1],
                ]],
            ],
        ];

        $this->transfer();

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

                if ($request->method() === 'POST' && str_ends_with($path, '/simple-transfer')) {
                    $this->created[] = $request->data();

                    return Http::response(CoreInventory::writeEnvelope(result: ['simpleTransferNum' => 'ST-DB2-0001']));
                }

                if ($request->method() === 'PATCH' && str_ends_with($path, '/authorize')) {
                    $this->authorized[] = basename(dirname($path));

                    return Http::response(CoreInventory::writeEnvelope());
                }

                throw new RuntimeException('Unexpected write: '.$request->method().' '.$url);
            }

            if ($host === self::SOURCE_HOST && str_ends_with($path, '/simple-transfer')) {
                $rows = $this->listedFirst;

                foreach ($this->transfers as $detail) {
                    // The list names the branches; it does not give their ids.
                    $rows[] = CoreInventory::stRow([
                        'simpleTransferNum' => $detail['simpleTransferNum'],
                        'originBranchName' => $detail['originBranchName'],
                        'statusID' => $detail['statusID'],
                        'statusName' => $detail['statusName'],
                    ]);
                }

                $limit = (int) ($query['limit'] ?? 20);
                $page = (int) ($query['page'] ?? 1);

                return $this->ok([
                    'count' => count($rows),
                    'data' => array_slice($rows, ($page - 1) * $limit, $limit),
                    'limit' => $limit, 'next' => '', 'page' => $page, 'prev' => '',
                ]);
            }

            if ($host === self::SOURCE_HOST && preg_match('#/simple-transfer/stock-check/([^/]+)$#', $path) === 1) {
                return $this->ok(['isStockHasBeenUsed' => false]);
            }

            if ($host === self::SOURCE_HOST && preg_match('#/simple-transfer/([^/]+)$#', $path, $match) === 1) {
                $detail = $this->transfers[rawurldecode($match[1])] ?? null;

                if ($detail === null) {
                    throw new RuntimeException('Unknown simple transfer: '.$path);
                }

                return $this->ok($detail);
            }

            if (str_ends_with($path, '/product/browse-transfer')) {
                return $this->paged($side['transfer'][(int) ($query['branchID'] ?? 0)] ?? []);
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

                throw new RuntimeException('Unknown product: '.$path);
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
     * 10 KG of BB-001 from Gudang Outlet to Dapur at Outlet Senopati, unless
     * the overrides say otherwise.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function transfer(array $overrides = [], string $number = self::NUMBER): void
    {
        $this->transfers[$number] = CoreInventory::stDetail([
            'simpleTransferNum' => $number,
            'additionalInfo' => 'Ke dapur',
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
        $detail = $this->transfers[self::NUMBER];
        $detail['simpleTransferDetails'][0] = [...$detail['simpleTransferDetails'][0], ...$overrides];
        $this->transfers[self::NUMBER] = $detail;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function sync(SyncStep $step, array $filters = []): SyncRun
    {
        $run = SyncRun::query()->create([
            'step' => $step,
            'document_type' => SyncDocumentType::SimpleTransfer,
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
    public function a_simple_transfer_is_pulled_for_the_period_with_its_origin_branch_and_status(): void
    {
        $run = $this->pull();
        $document = SyncDocument::query()->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentType::SimpleTransfer, $document->document_type);
        $this->assertSame('2026-03-24', $document->source_date?->toDateString());
        $this->assertSame(3, $document->source_branch_id);
        $this->assertSame('Outlet Senopati', $document->source_branch_name);
        $this->assertSame('New', $document->source_status_name);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/simple-transfer?')
            && str_contains($request->url(), 'dateFrom=2026-03-01')
            && str_contains($request->url(), 'dateTo=2026-03-31'));
    }

    #[Test]
    public function a_pull_for_a_branch_keeps_only_its_transfers_by_the_sources_own_branch_names(): void
    {
        $this->transfer(['originBranchID' => 5, 'originBranchName' => 'outlet kemang '], 'ST202603240002');

        $this->pull([5]);

        $document = SyncDocument::query()->sole();
        $this->assertSame('ST202603240002', $document->source_number);
        $this->assertSame(5, $document->source_branch_id);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/simple-transfer?')
            && str_contains($request->url(), 'ranchID'));
    }

    #[Test]
    public function a_pull_for_a_branch_reads_on_past_a_page_that_holds_none_of_its_transfers(): void
    {
        for ($i = 1; $i <= 100; $i++) {
            $this->listedFirst[] = CoreInventory::stRow([
                'simpleTransferNum' => sprintf('ST2026031%05d', $i),
                'originBranchName' => 'Outlet Kemang',
            ]);
        }

        $run = $this->pull([3]);

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame([self::NUMBER], SyncDocument::query()->pluck('source_number')->all());
    }

    #[Test]
    public function the_stock_figures_are_not_a_change_but_a_quantity_is(): void
    {
        $this->pull();
        $hash = SyncDocument::query()->sole()->payload_hash;

        $this->firstLine(['availableQty' => 2, 'stockQty' => 3]);
        $run = $this->pull();

        $this->assertSame(1, $run->counts['unchanged'] ?? null);

        $this->firstLine(['qty' => 11]);
        $this->pull();

        $this->assertNotSame($hash, SyncDocument::query()->sole()->payload_hash);
    }

    // ------------------------------------------------------------ validate

    #[Test]
    public function a_simple_transfer_whose_references_all_match_is_ready_with_a_draft_in_target_ids(): void
    {
        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            'date' => '2026-03-24',
            'branchId' => null,
            'locationId' => 3000,
            'destinationBranchId' => null,
            'destinationLocationId' => 3001,
            'notes' => 'Ke dapur [SYNC default: '.self::NUMBER.']',
            'lines' => [
                ['productDetailId' => 9001, 'qty' => 10, 'requestQty' => null, 'purposeId' => null, 'cost' => null, 'notes' => null, 'productId' => null],
            ],
        ], $document->resolved_payload);
    }

    #[Test]
    public function a_destination_location_the_target_does_not_have_blocks_the_transfer(): void
    {
        $this->esb[self::TARGET_HOST]['locations'] = [
            ['locationID' => 3000, 'locationName' => 'Gudang Outlet', 'branchID' => 30, 'flagActive' => 1],
        ];

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Blocked, $document->status);
        $this->assertSame(['Location "Dapur": db2 has no active location with this name for branch SNP.'], $document->block_reasons);
    }

    #[Test]
    public function a_product_detail_the_source_transfer_list_does_not_have_blocks_the_transfer(): void
    {
        $this->esb[self::SOURCE_HOST]['transfer'] = [];

        $document = $this->pullAndValidate();

        $this->assertSame(
            ['Line 1: product detail #501 (Beras Premium) cannot be found at default, so its code is not known.'],
            $document->block_reasons,
        );
    }

    #[Test]
    public function the_same_product_twice_is_allowed_as_the_erp_allows_it(): void
    {
        $detail = $this->transfers[self::NUMBER];
        $detail['simpleTransferDetails'][] = [...$detail['simpleTransferDetails'][0], 'qty' => 2];
        $this->transfers[self::NUMBER] = $detail;

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertCount(2, $document->resolved_payload['lines']);
    }

    #[Test]
    public function assets_a_cost_center_a_project_and_a_zero_quantity_block_the_transfer(): void
    {
        $this->transfer([
            'costCenterID' => 4, 'costCenterName' => 'Operasional',
            'projectID' => 6, 'projectName' => 'Renovasi',
            'simpleTransferAssets' => [['assetID' => 1]],
        ]);
        $this->firstLine(['qty' => 0]);

        $document = $this->pullAndValidate();

        $this->assertSame([
            'It transfers assets: asset transfers are not synced.',
            'Cost center "Operasional": matching cost centers in db2 is not supported yet.',
            'Project "Renovasi": matching projects in db2 is not supported yet.',
            'Line 1: the quantity must be more than zero.',
        ], $document->block_reasons);
    }

    #[Test]
    public function only_get_requests_are_made_while_validating_and_the_source_is_read_with_its_own_token(): void
    {
        $this->pullAndValidate();

        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::SOURCE_HOST.'/product/browse-transfer')
            && str_contains($request->url(), 'branchID=3')
            && $request->hasHeader('Authorization', 'Bearer token-db1'));
    }

    // ---------------------------------------------------------------- push

    #[Test]
    public function a_ready_transfer_is_created_on_the_target_with_target_locations(): void
    {
        $this->pullAndValidate();

        $run = $this->sync(SyncStep::Push);
        $document = SyncDocument::query()->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentStatus::Synced, $document->status);
        $this->assertSame('ST-DB2-0001', $document->target_number);
        $this->assertSame([], $this->authorized);

        $this->assertSame([[
            'simpleTransferDate' => '2026-03-24',
            'originLocationID' => 3000,
            'destinationLocationID' => 3001,
            'additionalInfo' => 'Ke dapur [SYNC default: '.self::NUMBER.']',
            'simpleTransferDetails' => [
                ['productDetailID' => 9001, 'qty' => 10],
            ],
        ]], $this->created);
    }

    #[Test]
    public function a_transfer_authorized_at_the_source_is_authorized_on_the_target(): void
    {
        $this->transfer(['statusID' => 3, 'statusName' => 'Authorized']);
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $this->assertSame(SyncDocumentStatus::Approved, SyncDocument::query()->sole()->status);
        $this->assertSame(['ST-DB2-0001'], $this->authorized);
    }
}
