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
 * Goods transfer requests, the fourth transaction the sync carries
 * (TODO-sync-transaksi.md Phase 5.1).
 *
 * B1 "match by code": the origin and destination branches by their code,
 * the origin location by its name on the matched branch (locations have no
 * code), each line's product by its code and unit. A request raised from
 * purchase requests points at their db2 numbers, so those must have been
 * sent first. Asset requests, cost centers and projects are not synced.
 */
class GoodsTransferRequestSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const NUMBER = CoreInventory::GTR;

    private const PR = 'PR202603190001';

    /**
     * Per host: branches, locations, and (target) products by code, each
     * with its units.
     *
     * @var array<string, array{branches: list<array<string, mixed>>, locations: list<array<string, mixed>>, products: list<array<string, mixed>>}>
     */
    private array $esb = [];

    /**
     * The source's transfer requests: details by number.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $requests = [];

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
                ['branchID' => 1, 'branchName' => 'Gudang Pusat', 'branchCode' => 'GDP'],
                ['branchID' => 3, 'branchName' => 'Outlet Senopati', 'branchCode' => 'SNP'],
                ['branchID' => 5, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG'],
            ],
            'locations' => [
                ['locationID' => 100, 'locationName' => 'Gudang Utama', 'branchID' => 1, 'flagActive' => 1],
            ],
            'products' => [],
        ];

        $this->esb[self::TARGET_HOST] = [
            'branches' => [
                ['branchID' => 10, 'branchName' => 'Gudang Pusat (DB2)', 'branchCode' => 'gdp'],
                ['branchID' => 30, 'branchName' => 'Senopati (DB2)', 'branchCode' => 'SNP'],
            ],
            'locations' => [
                // Same name on another branch: not a match for branch 10.
                ['locationID' => 1001, 'locationName' => 'Gudang Utama', 'branchID' => 30, 'flagActive' => 1],
                ['locationID' => 1000, 'locationName' => 'gudang  utama ', 'branchID' => 10, 'flagActive' => 1],
            ],
            'products' => [
                // The ESB matches productCode partially: BB-0011 comes back too.
                ['productID' => 901, 'productCode' => 'BB-0011', 'productName' => 'Beras Lain', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 9101, 'uomName' => 'KG', 'flagActive' => 1],
                ]],
                ['productID' => 900, 'productCode' => 'bb-001', 'productName' => 'Beras Premium', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 9002, 'uomName' => 'SAK', 'flagActive' => 1],
                    ['productDetailID' => 9001, 'uomName' => 'kg', 'flagActive' => 1],
                ]],
            ],
        ];

        $this->transferRequest();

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

                if ($request->method() === 'POST' && str_ends_with($path, '/inventory/goods-transfer-request')) {
                    $this->created[] = $request->data();

                    return Http::response(CoreInventory::writeEnvelope(result: ['transferNum' => 'GTR-DB2-0001']));
                }

                if ($request->method() === 'PATCH' && str_ends_with($path, '/authorize')) {
                    $this->authorized[] = basename(dirname($path));

                    return Http::response(CoreInventory::writeEnvelope());
                }

                throw new RuntimeException('Unexpected write: '.$request->method().' '.$url);
            }

            if ($host === self::SOURCE_HOST && str_ends_with($path, '/inventory/goods-transfer-request')) {
                $rows = [];

                foreach ($this->requests as $detail) {
                    if (isset($query['originBranchID']) && (int) $query['originBranchID'] !== $detail['originBranchID']) {
                        continue;
                    }

                    // The list names the origin branch; it does not give its id.
                    $rows[] = CoreInventory::gtrRow([
                        'transferNum' => $detail['transferNum'],
                        'originBranch' => $detail['originBranchName'],
                        'statusID' => $detail['statusID'],
                        'statusName' => $detail['statusName'],
                    ]);
                }

                return Http::response(CoreInventory::listResponse($path, $rows, count($rows)));
            }

            if ($host === self::SOURCE_HOST && preg_match('#/inventory/goods-transfer-request/([^/]+)$#', $path, $match) === 1) {
                $detail = $this->requests[rawurldecode($match[1])] ?? null;

                if ($detail === null) {
                    throw new RuntimeException('Unknown transfer request: '.$path);
                }

                return $this->ok($detail);
            }

            if (str_ends_with($path, '/product/list')) {
                $code = strtoupper((string) ($query['productCode'] ?? ''));

                $rows = array_values(array_map(
                    static fn (array $product): array => array_diff_key($product, ['units' => true]),
                    array_filter($side['products'], static fn (array $product): bool => str_contains(strtoupper($product['productCode']), $code)),
                ));

                return $this->ok(['count' => count($rows), 'data' => $rows, 'limit' => 50, 'next' => '', 'page' => 1, 'prev' => '']);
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
     * A request from Gudang Pusat (location Gudang Utama) to Outlet
     * Senopati, raised from no purchase request, unless the overrides say
     * otherwise.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function transferRequest(array $overrides = [], string $number = self::NUMBER): void
    {
        $this->requests[$number] = CoreInventory::gtrDetail([
            'transferNum' => $number,
            'statusID' => 1,
            'statusName' => 'New',
            'purchaseRequestNum' => [],
            ...$overrides,
        ])['result'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function firstLine(array $overrides): void
    {
        $detail = $this->requests[self::NUMBER];
        $detail['transferDetails'][0] = [...$detail['transferDetails'][0], ...$overrides];
        $this->requests[self::NUMBER] = $detail;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function sync(SyncStep $step, array $filters = []): SyncRun
    {
        $run = SyncRun::query()->create([
            'step' => $step,
            'document_type' => SyncDocumentType::GoodsTransferRequest,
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

    /**
     * The purchase request this transfer request was raised from, already
     * sent to db2 (or not, per the status).
     */
    private function purchaseRequestSent(SyncDocumentStatus $status = SyncDocumentStatus::Synced, ?string $targetNumber = 'PR-DB2-0007'): void
    {
        SyncDocument::query()->create([
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'source_number' => self::PR,
            'source_date' => '2026-03-19',
            'source_branch_id' => 3,
            'source_branch_name' => 'Outlet Senopati',
            'source_status_id' => 3,
            'source_status_name' => 'Authorized',
            'payload' => ['number' => self::PR],
            'payload_hash' => str_repeat('a', 64),
            'status' => $status,
            'target_number' => $targetNumber,
        ]);
    }

    // ---------------------------------------------------------------- pull

    #[Test]
    public function a_transfer_request_is_pulled_for_the_period_with_its_origin_branch_and_status(): void
    {
        $this->transferRequest(['statusID' => 3, 'statusName' => 'Authorized']);

        $run = $this->pull();
        $document = SyncDocument::query()->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentType::GoodsTransferRequest, $document->document_type);
        $this->assertSame('2026-03-20', $document->source_date?->toDateString());
        $this->assertSame('Gudang Pusat', $document->source_branch_name);
        $this->assertSame('Authorized', $document->source_status_name);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/inventory/goods-transfer-request?')
            && str_contains($request->url(), 'dateFrom=2026-03-01')
            && str_contains($request->url(), 'dateTo=2026-03-31'));
    }

    #[Test]
    public function a_pull_for_one_branch_asks_the_source_for_that_origin_branch(): void
    {
        $this->transferRequest(['originBranchID' => 5, 'originBranchName' => 'Outlet Kemang'], 'GTR202603200002');

        $this->pull([5]);

        $document = SyncDocument::query()->sole();
        $this->assertSame('GTR202603200002', $document->source_number);
        $this->assertSame(5, $document->source_branch_id);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/inventory/goods-transfer-request?')
            && str_contains($request->url(), 'originBranchID=5'));
    }

    #[Test]
    public function a_pull_for_several_branches_keeps_only_theirs_by_the_sources_own_branch_names(): void
    {
        $this->transferRequest(['originBranchID' => 5, 'originBranchName' => 'Outlet Kemang'], 'GTR202603200002');
        $this->transferRequest(['originBranchID' => 3, 'originBranchName' => 'Outlet Senopati'], 'GTR202603200003');

        $this->pull([1, 5]);

        $this->assertEqualsCanonicalizing(
            [self::NUMBER => 1, 'GTR202603200002' => 5],
            SyncDocument::query()->pluck('source_branch_id', 'source_number')->all(),
        );
    }

    #[Test]
    public function stock_figures_and_status_are_not_a_change_but_a_quantity_is(): void
    {
        $this->pull();
        $hash = SyncDocument::query()->sole()->payload_hash;

        $this->transferRequest(['statusID' => 6, 'statusName' => 'Delivering', 'canEdit' => true]);
        $this->firstLine(['availableQty' => 10, 'stockQty' => 12, 'pendingQty' => 0]);
        $run = $this->pull();

        $this->assertSame(1, $run->counts['unchanged'] ?? null);
        $this->assertSame($hash, SyncDocument::query()->sole()->payload_hash);

        $this->firstLine(['qty' => 21]);
        $this->pull();

        $this->assertNotSame($hash, SyncDocument::query()->sole()->payload_hash);
    }

    // ------------------------------------------------------------ validate

    #[Test]
    public function a_transfer_request_whose_references_all_match_is_ready_with_a_draft_in_target_ids(): void
    {
        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            'date' => '2026-03-20',
            'branchId' => 10,
            'locationId' => 1000,
            'destinationBranchId' => 30,
            'destinationLocationId' => null,
            'notes' => 'Restock outlet [SYNC default: '.self::NUMBER.']',
            'lines' => [
                ['productDetailId' => 9001, 'qty' => 20, 'requestQty' => 25, 'purposeId' => null, 'cost' => null, 'notes' => null, 'productId' => null],
            ],
            'purchaseRequestNumbers' => [],
        ], $document->resolved_payload);
    }

    #[Test]
    public function a_transfer_request_without_an_origin_location_is_ready_without_one(): void
    {
        $this->transferRequest(['originLocationID' => 0, 'originLocationName' => '']);

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertNull($document->resolved_payload['locationId']);
    }

    #[Test]
    public function an_origin_location_the_target_branch_does_not_have_blocks_the_request(): void
    {
        $this->esb[self::TARGET_HOST]['locations'] = [
            ['locationID' => 1001, 'locationName' => 'Gudang Utama', 'branchID' => 30, 'flagActive' => 1],
        ];

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Blocked, $document->status);
        $this->assertSame(['Location "Gudang Utama": db2 has no active location with this name for branch GDP.'], $document->block_reasons);
    }

    #[Test]
    public function a_destination_branch_the_target_does_not_have_blocks_the_request(): void
    {
        $this->esb[self::TARGET_HOST]['branches'] = [
            ['branchID' => 10, 'branchName' => 'Gudang Pusat (DB2)', 'branchCode' => 'GDP'],
        ];

        $document = $this->pullAndValidate();

        $this->assertSame(['Branch "Outlet Senopati" (code SNP): db2 has no active branch with this code.'], $document->block_reasons);
    }

    #[Test]
    public function a_product_code_the_target_does_not_have_blocks_the_request(): void
    {
        $this->esb[self::TARGET_HOST]['products'] = [];

        $document = $this->pullAndValidate();

        $this->assertSame(['Line 1: product BB-001 is not in db2.'], $document->block_reasons);
    }

    #[Test]
    public function a_unit_the_target_product_does_not_have_blocks_the_request(): void
    {
        $this->firstLine(['uomName' => 'PACK']);

        $document = $this->pullAndValidate();

        $this->assertSame(['Line 1: product BB-001 has no unit "PACK" in db2 (it has: SAK, kg).'], $document->block_reasons);
    }

    #[Test]
    public function an_inactive_target_product_blocks_the_request(): void
    {
        $this->esb[self::TARGET_HOST]['products'][1]['flagActive'] = 0;

        $document = $this->pullAndValidate();

        $this->assertSame(['Line 1: product BB-001 is inactive in db2.'], $document->block_reasons);
    }

    #[Test]
    public function a_line_without_a_positive_quantity_or_the_same_product_twice_is_blocked(): void
    {
        $detail = $this->requests[self::NUMBER];
        $detail['transferDetails'][] = [...$detail['transferDetails'][0], 'qty' => 0];
        $this->requests[self::NUMBER] = $detail;

        $document = $this->pullAndValidate();

        $this->assertSame([
            'Line 2: the quantity must be more than zero.',
            'Line 2: product BB-001 (KG) is already on line 1.',
        ], $document->block_reasons);
    }

    #[Test]
    public function an_asset_request_a_cost_center_and_a_project_block_the_request(): void
    {
        $this->transferRequest(['categoryTypeID' => 3, 'costCenter' => 'Operasional', 'project' => 'Renovasi']);

        $document = $this->pullAndValidate();

        $this->assertSame([
            'It transfers assets: asset transfer requests are not synced.',
            'Cost center "Operasional": matching cost centers in db2 is not supported yet.',
            'Project "Renovasi": matching projects in db2 is not supported yet.',
        ], $document->block_reasons);
    }

    #[Test]
    public function a_request_raised_from_a_purchase_request_not_yet_sent_is_blocked(): void
    {
        $this->transferRequest(['purchaseRequestNum' => [self::PR]]);
        $this->purchaseRequestSent(SyncDocumentStatus::Ready, null);

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Blocked, $document->status);
        $this->assertSame([
            'Purchase request '.self::PR.' has not been sent to db2 yet: send it first, then validate again.',
        ], $document->block_reasons);
    }

    #[Test]
    public function a_request_raised_from_a_purchase_request_already_sent_points_at_its_db2_number(): void
    {
        $this->transferRequest(['purchaseRequestNum' => [self::PR]]);
        $this->purchaseRequestSent();

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame(['PR-DB2-0007'], $document->resolved_payload['purchaseRequestNumbers']);
    }

    #[Test]
    public function only_get_requests_are_made_while_validating_and_db2_is_read_with_its_own_token(): void
    {
        $this->pullAndValidate();

        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::TARGET_HOST.'/product/list')
            && $request->hasHeader('Authorization', 'Bearer token-db2'));
    }

    // ---------------------------------------------------------------- push

    #[Test]
    public function a_ready_transfer_request_is_created_on_the_target_with_target_ids(): void
    {
        $this->pullAndValidate();

        $run = $this->sync(SyncStep::Push);
        $document = SyncDocument::query()->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentStatus::Synced, $document->status);
        $this->assertSame('GTR-DB2-0001', $document->target_number);
        $this->assertSame([], $this->authorized);

        $this->assertCount(1, $this->created);
        $this->assertSame([
            'transferDate' => '2026-03-20',
            'originBranchID' => 10,
            'originLocationID' => 1000,
            'destinationBranchID' => 30,
            'categoryTypeID' => 1,
            'additionalInfo' => 'Restock outlet [SYNC default: '.self::NUMBER.']',
            'purchaseRequestNum' => null,
            'transferDetailAssets' => [],
            'transferDetails' => [
                ['productDetailID' => 9001, 'qty' => 20, 'requestQty' => 25],
            ],
        ], $this->created[0]);
    }

    #[Test]
    public function a_request_raised_from_a_sent_purchase_request_is_created_pointing_at_its_db2_number(): void
    {
        $this->transferRequest(['purchaseRequestNum' => [self::PR]]);
        $this->purchaseRequestSent();
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $this->assertSame(['PR-DB2-0007'], $this->created[0]['purchaseRequestNum'] ?? null);
    }

    #[Test]
    public function a_request_authorized_or_further_along_at_the_source_is_authorized_on_the_target(): void
    {
        $this->transferRequest(['statusID' => 6, 'statusName' => 'Delivering']);
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $document = SyncDocument::query()->where('source_number', self::NUMBER)->sole();
        $this->assertSame(SyncDocumentStatus::Approved, $document->status);
        $this->assertSame(['GTR-DB2-0001'], $this->authorized);
    }
}
