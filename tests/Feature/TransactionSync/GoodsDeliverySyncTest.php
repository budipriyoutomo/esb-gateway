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
 * Goods deliveries, the first document the sync raises from another one
 * (TODO-sync-transaksi.md Phase 5.2, Usulan §6.8).
 *
 * The ERP creates a delivery from its reference: POST
 * /inventory/goods-delivery/{refNum}. On the target that reference is the
 * transfer request the gateway sent there, so a delivery waits until its
 * transfer request is sent, and then points at the target's number. Only
 * deliveries of transfer requests are carried. B1 "match by code": the
 * origin branch by its code, its location by name, each product by its code
 * and unit.
 */
class GoodsDeliverySyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const NUMBER = CoreInventory::GD;

    private const TARGET_TRANSFER = 'TF-DB2-0001';

    /**
     * @var array<string, array{branches: list<array<string, mixed>>, locations: list<array<string, mixed>>, products: list<array<string, mixed>>}>
     */
    private array $esb = [];

    /**
     * The source's goods deliveries: details by number.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $deliveries = [];

    /** @var list<array{path: string, body: array<string, mixed>}> */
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
            ],
            'locations' => [
                ['locationID' => 100, 'locationName' => 'Gudang Utama', 'branchID' => 1, 'flagActive' => 1],
            ],
            'products' => [],
        ];

        $this->esb[self::TARGET_HOST] = [
            'branches' => [
                ['branchID' => 10, 'branchName' => 'Gudang Pusat (DB2)', 'branchCode' => 'gdp'],
            ],
            'locations' => [
                ['locationID' => 1000, 'locationName' => 'gudang utama', 'branchID' => 10, 'flagActive' => 1],
            ],
            'products' => [
                ['productID' => 900, 'productCode' => 'bb-001', 'productName' => 'Beras Premium', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 9001, 'uomName' => 'kg', 'flagActive' => 1],
                ]],
            ],
        ];

        $this->delivery();
        $this->transferSent();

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

                if ($request->method() === 'POST' && preg_match('#/inventory/goods-delivery/([^/]+)$#', $path, $match) === 1) {
                    $this->created[] = ['path' => rawurldecode($match[1]), 'body' => $request->data()];

                    return Http::response(CoreInventory::writeEnvelope(result: ['goodsDeliveryNum' => 'GD-DB2-0001']));
                }

                if ($request->method() === 'PATCH' && str_ends_with($path, '/authorize')) {
                    $this->authorized[] = basename(dirname($path));

                    return Http::response(CoreInventory::writeEnvelope());
                }

                throw new RuntimeException('Unexpected write: '.$request->method().' '.$url);
            }

            if ($host === self::SOURCE_HOST && str_ends_with($path, '/inventory/goods-delivery')) {
                $rows = [
                    // A "Pending" row: a transfer request not delivered yet,
                    // with no number of its own.
                    CoreInventory::gdRow(['goodsDeliveryNum' => '', 'referenceNumber' => 'GTR202603200009', 'statusID' => 33, 'statusName' => 'Pending']),
                ];

                foreach ($this->deliveries as $detail) {
                    if (isset($query['branchID']) && (int) $query['branchID'] !== $detail['originBranchID']) {
                        continue;
                    }

                    $rows[] = CoreInventory::gdRow([
                        'goodsDeliveryNum' => $detail['goodsDeliveryNum'],
                        'originBranchID' => $detail['originBranchID'],
                        'originBranchName' => $detail['originBranch'],
                        'statusID' => $detail['statusID'],
                        'statusName' => $detail['statusName'],
                    ]);
                }

                return Http::response(CoreInventory::listResponse($path, $rows, count($rows)));
            }

            if ($host === self::SOURCE_HOST && str_ends_with($path, '/inventory/goods-delivery/get-details-outstanding-qty')) {
                return Http::response(CoreInventory::gdOutstanding());
            }

            if ($host === self::SOURCE_HOST && preg_match('#/inventory/goods-delivery/([^/]+)$#', $path, $match) === 1) {
                $detail = $this->deliveries[rawurldecode($match[1])] ?? null;

                if ($detail === null) {
                    throw new RuntimeException('Unknown goods delivery: '.$path);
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

                return Http::response(CoreInventory::writeEnvelope('EC03100004', 'Data not found', 'error'), 404);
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
     * A delivery of 20 KG of BB-001 from Gudang Pusat (location Gudang
     * Utama), raised from transfer request GTR202603200001, unless the
     * overrides say otherwise.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function delivery(array $overrides = [], string $number = self::NUMBER): void
    {
        $this->deliveries[$number] = CoreInventory::gdDetail([
            'goodsDeliveryNum' => $number,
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
        $detail = $this->deliveries[self::NUMBER];
        $detail['goodsDeliveryDetails'][0] = [...$detail['goodsDeliveryDetails'][0], ...$overrides];
        $this->deliveries[self::NUMBER] = $detail;
    }

    /**
     * The transfer request the delivery was raised from, as this sync sent
     * it to db2.
     */
    private function transferSent(SyncDocumentStatus $status = SyncDocumentStatus::Synced): SyncDocument
    {
        return SyncDocument::query()->create([
            'document_type' => SyncDocumentType::GoodsTransferRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'source_number' => CoreInventory::GTR,
            'payload' => ['number' => CoreInventory::GTR],
            'payload_hash' => hash('sha256', CoreInventory::GTR),
            'status' => $status,
            'target_number' => $status === SyncDocumentStatus::Synced ? self::TARGET_TRANSFER : null,
            'pulled_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function sync(SyncStep $step, array $filters = []): SyncRun
    {
        $run = SyncRun::query()->create([
            'step' => $step,
            'document_type' => SyncDocumentType::GoodsDelivery,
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
    public function a_goods_delivery_is_pulled_with_its_origin_branch_and_pending_rows_are_not(): void
    {
        $this->delivery(['statusID' => 3, 'statusName' => 'Authorized']);

        $run = $this->pull([1]);
        $document = SyncDocument::query()->where('document_type', SyncDocumentType::GoodsDelivery)->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(self::NUMBER, $document->source_number);
        $this->assertSame('2026-03-21', $document->source_date?->toDateString());
        $this->assertSame(1, $document->source_branch_id);
        $this->assertSame('Gudang Pusat', $document->source_branch_name);
        $this->assertSame('Authorized', $document->source_status_name);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/inventory/goods-delivery?')
            && str_contains($request->url(), 'branchID=1'));
    }

    #[Test]
    public function the_status_is_not_a_change_but_a_quantity_is(): void
    {
        $this->pull();
        $hash = SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash;

        $this->delivery(['statusID' => 3, 'statusName' => 'Authorized']);
        $this->pull();
        $this->assertSame($hash, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash);

        $this->firstLine(['deliveryQty' => 18]);
        $this->pull();
        $this->assertNotSame($hash, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash);
    }

    // ------------------------------------------------------------ validate

    #[Test]
    public function a_delivery_of_a_sent_transfer_request_is_ready_and_points_at_the_targets_number(): void
    {
        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            'date' => '2026-03-21',
            'branchId' => 10,
            'locationId' => 1000,
            'destinationBranchId' => null,
            'destinationLocationId' => null,
            'notes' => 'Via truck B 1234 [SYNC default: '.self::NUMBER.']',
            'lines' => [
                ['productDetailId' => 9001, 'qty' => 20, 'requestQty' => null, 'purposeId' => null, 'cost' => null, 'notes' => 'Fragile', 'productId' => null],
            ],
            'referenceNumber' => self::TARGET_TRANSFER,
        ], $document->resolved_payload);
    }

    #[Test]
    public function a_delivery_whose_transfer_request_is_not_sent_yet_waits_for_it(): void
    {
        SyncDocument::query()->where('document_type', SyncDocumentType::GoodsTransferRequest)->delete();
        $this->transferSent(SyncDocumentStatus::Ready);

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Blocked, $document->status);
        $this->assertSame(
            ['Goods transfer request '.CoreInventory::GTR.' has not been sent to db2 yet: send it first, then validate again.'],
            $document->block_reasons,
        );
    }

    #[Test]
    public function a_delivery_of_anything_but_a_transfer_request_is_not_synced(): void
    {
        $this->delivery(['transType' => 'Sales Order', 'referenceNumber' => 'SO202603200001']);

        $document = $this->pullAndValidate();

        $this->assertSame(
            ['It delivers Sales Order SO202603200001: only deliveries of transfer requests are synced.'],
            $document->block_reasons,
        );
    }

    #[Test]
    public function assets_addresses_expiry_batches_cost_centers_and_projects_are_not_carried_yet(): void
    {
        $this->delivery([
            'goodsDeliveryAssetDetails' => [['assetID' => 'AST-01']],
            'goodsDeliveryMultiAddress' => [['address' => 'Jl. Satu', 'recipient' => 'Ani', 'sender' => 'Budi', 'details' => []]],
            'costCenterID' => 4,
            'costCenter' => 'Dapur',
            'projectID' => 6,
            'project' => 'Renovasi',
        ]);
        $this->firstLine(['expiredDate' => [['expiredDate' => '2026-06-01', 'qty' => 20]]]);

        $document = $this->pullAndValidate();

        $this->assertSame([
            'Asset deliveries are not synced.',
            'Deliveries to several addresses are not synced yet.',
            'Expiry batches are not synced yet.',
            'Cost center "Dapur": matching cost centers in db2 is not supported yet.',
            'Project "Renovasi": matching projects in db2 is not supported yet.',
        ], $document->block_reasons);
    }

    #[Test]
    public function a_location_the_target_branch_does_not_have_blocks_the_delivery(): void
    {
        $this->esb[self::TARGET_HOST]['locations'] = [];

        $document = $this->pullAndValidate();

        $this->assertSame(['Location "Gudang Utama": db2 has no active location with this name for branch GDP.'], $document->block_reasons);
    }

    #[Test]
    public function a_negative_quantity_is_blocked(): void
    {
        $this->firstLine(['deliveryQty' => -1]);

        $document = $this->pullAndValidate();

        $this->assertSame(['Line 1: the quantity cannot be below zero.'], $document->block_reasons);
    }

    // ---------------------------------------------------------------- push

    #[Test]
    public function a_ready_delivery_is_created_from_the_targets_transfer_request_and_authorized_like_the_source(): void
    {
        $this->delivery(['statusID' => 3, 'statusName' => 'Authorized']);
        $this->pullAndValidate();

        $run = $this->sync(SyncStep::Push);
        $document = SyncDocument::query()->where('source_number', self::NUMBER)->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentStatus::Approved, $document->status);
        $this->assertSame('GD-DB2-0001', $document->target_number);
        $this->assertSame(['GD-DB2-0001'], $this->authorized);

        $this->assertSame([[
            'path' => self::TARGET_TRANSFER,
            'body' => [
                'goodsDeliveryDate' => '2026-03-21',
                'locationID' => 1000,
                'additionalInfo' => 'Via truck B 1234 [SYNC default: '.self::NUMBER.']',
                'goodsDeliveryDetails' => [
                    ['productDetailID' => 9001, 'qty' => 20, 'notes' => 'Fragile'],
                ],
            ],
        ]], $this->created);
    }

    #[Test]
    public function a_new_delivery_at_the_source_stays_a_draft_on_the_target(): void
    {
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $this->assertSame(SyncDocumentStatus::Synced, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->status);
        $this->assertSame([], $this->authorized);
    }
}
