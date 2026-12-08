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
 * Goods receipts of deliveries (TODO-sync-transaksi.md Phase 5.2, Usulan
 * §6.8).
 *
 * The ERP creates a receipt from its reference: POST
 * /inventory/goods-receipt/{refNum}. A receipt of a goods delivery waits
 * until the gateway has sent that delivery, and then points at the target's
 * number. Receipts of purchase orders wait for Phase 5.3 (no purchase order
 * sync yet). A receipt line names its product as well as the product detail,
 * so the target's product id is sent too.
 */
class GoodsReceiptSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const NUMBER = CoreInventory::GR;

    private const TARGET_DELIVERY = 'GD-DB2-0001';

    /**
     * @var array<string, array{branches: list<array<string, mixed>>, locations: list<array<string, mixed>>, products: list<array<string, mixed>>}>
     */
    private array $esb = [];

    /**
     * The source's goods receipts: details by number.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $receipts = [];

    /** @var list<array{path: string, body: array<string, mixed>}> */
    private array $created = [];

    /** @var array<string, mixed>|null what the create answers; null: the saved receipt with its number */
    private ?array $createResult = null;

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
            ],
            'locations' => [
                ['locationID' => 300, 'locationName' => 'Gudang Outlet', 'branchID' => 3, 'flagActive' => 1],
            ],
            'products' => [],
        ];

        $this->esb[self::TARGET_HOST] = [
            'branches' => [
                ['branchID' => 30, 'branchName' => 'Senopati (DB2)', 'branchCode' => 'snp'],
            ],
            'locations' => [
                ['locationID' => 3000, 'locationName' => 'gudang outlet', 'branchID' => 30, 'flagActive' => 1],
            ],
            'products' => [
                ['productID' => 900, 'productCode' => 'bb-001', 'productName' => 'Beras Premium', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 9001, 'uomName' => 'kg', 'flagActive' => 1],
                ]],
            ],
        ];

        $this->receipt();
        $this->deliverySent();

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

                if ($request->method() === 'POST' && preg_match('#/inventory/goods-receipt/([^/]+)$#', $path, $match) === 1) {
                    $this->created[] = ['path' => rawurldecode($match[1]), 'body' => $request->data()];

                    // The create answers with the saved receipt.
                    return Http::response(CoreInventory::writeEnvelope(result: $this->createResult ?? [...$request->data(), 'goodsReceiptNum' => 'GR-DB2-0001']));
                }

                if ($request->method() === 'PATCH' && str_ends_with($path, '/authorize')) {
                    $this->authorized[] = basename(dirname($path));

                    return Http::response(CoreInventory::writeEnvelope());
                }

                throw new RuntimeException('Unexpected write: '.$request->method().' '.$url);
            }

            if ($host === self::SOURCE_HOST && str_ends_with($path, '/inventory/goods-receipt')) {
                $rows = [CoreInventory::grRow(['goodsReceiptNum' => '', 'refNum' => 'GD202603210009', 'statusID' => 33, 'statusName' => 'Pending'])];

                foreach ($this->receipts as $detail) {
                    if (isset($query['branchID']) && (int) $query['branchID'] !== $detail['branchID']) {
                        continue;
                    }

                    $rows[] = CoreInventory::grRow([
                        'goodsReceiptNum' => $detail['goodsReceiptNum'],
                        'refNum' => $detail['refNum'],
                        'branchID' => $detail['branchID'],
                        'branchName' => $detail['branchName'],
                        'statusID' => $detail['statusID'],
                        'statusName' => $detail['statusName'],
                        'transType' => $detail['transType'],
                    ]);
                }

                return Http::response(CoreInventory::listResponse($path, $rows, count($rows)));
            }

            if ($host === self::SOURCE_HOST && preg_match('#/inventory/goods-receipt/stock-check/([^/]+)$#', $path, $match) === 1) {
                return Http::response(CoreInventory::stockCheck(false, $path));
            }

            if ($host === self::SOURCE_HOST && preg_match('#/inventory/goods-receipt/([^/]+)$#', $path, $match) === 1) {
                $detail = $this->receipts[rawurldecode($match[1])] ?? null;

                if ($detail === null) {
                    throw new RuntimeException('Unknown goods receipt: '.$path);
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
     * A receipt at Outlet Senopati (location Gudang Outlet) of 20 KG of
     * BB-001 from goods delivery GD202603210001, unless the overrides say
     * otherwise. The vendor's name for that reference type is not
     * documented ("Goods Delivery" is assumed, docs/esb/open-questions.md
     * 3.2); only "Purchase Order" is told apart.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function receipt(array $overrides = [], string $number = self::NUMBER): void
    {
        $this->receipts[$number] = CoreInventory::grDetail([
            'goodsReceiptNum' => $number,
            'refNum' => CoreInventory::GD,
            'transType' => 'Goods Delivery',
            'linkGoodsDeliveryNum' => CoreInventory::GD,
            'purchaseInvoice' => [],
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
        $detail = $this->receipts[self::NUMBER];
        $detail['goodsReceiptDetail'][0] = [...$detail['goodsReceiptDetail'][0], ...$overrides];
        $this->receipts[self::NUMBER] = $detail;
    }

    private function deliverySent(SyncDocumentStatus $status = SyncDocumentStatus::Approved): SyncDocument
    {
        return SyncDocument::query()->create([
            'document_type' => SyncDocumentType::GoodsDelivery,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'source_number' => CoreInventory::GD,
            'payload' => ['number' => CoreInventory::GD],
            'payload_hash' => hash('sha256', CoreInventory::GD),
            'status' => $status,
            'target_number' => $status->isSent() ? self::TARGET_DELIVERY : null,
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
            'document_type' => SyncDocumentType::GoodsReceipt,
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

    private function pull(): SyncRun
    {
        return $this->sync(SyncStep::Pull, ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_ids' => [3]]);
    }

    private function pullAndValidate(): SyncDocument
    {
        $this->pull();
        $this->sync(SyncStep::Validate);

        return SyncDocument::query()->where('source_number', self::NUMBER)->sole();
    }

    // ---------------------------------------------------------------- pull

    #[Test]
    public function a_goods_receipt_is_pulled_with_its_receiving_branch_and_pending_rows_are_not(): void
    {
        $run = $this->pull();
        $document = SyncDocument::query()->where('document_type', SyncDocumentType::GoodsReceipt)->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(self::NUMBER, $document->source_number);
        $this->assertSame('2026-03-22', $document->source_date?->toDateString());
        $this->assertSame(3, $document->source_branch_id);
        $this->assertSame('Outlet Senopati', $document->source_branch_name);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/inventory/goods-receipt?')
            && str_contains($request->url(), 'branchID=3'));
    }

    // ------------------------------------------------------------ validate

    #[Test]
    public function a_receipt_of_a_sent_delivery_is_ready_with_the_targets_product_and_reference(): void
    {
        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            'date' => '2026-03-22',
            'branchId' => 30,
            'locationId' => 3000,
            'destinationBranchId' => null,
            'destinationLocationId' => null,
            'notes' => 'Partial [SYNC default: '.self::NUMBER.']',
            'lines' => [
                ['productDetailId' => 9001, 'qty' => 20, 'requestQty' => null, 'purposeId' => null, 'cost' => null, 'notes' => null, 'productId' => 900],
            ],
            'referenceNumber' => self::TARGET_DELIVERY,
        ], $document->resolved_payload);
    }

    #[Test]
    public function a_receipt_whose_delivery_is_not_sent_yet_waits_for_it(): void
    {
        SyncDocument::query()->where('document_type', SyncDocumentType::GoodsDelivery)->delete();

        $document = $this->pullAndValidate();

        $this->assertSame(
            ['Goods delivery '.CoreInventory::GD.' has not been sent to db2 yet: send it first, then validate again.'],
            $document->block_reasons,
        );
    }

    #[Test]
    public function a_receipt_of_a_purchase_order_waits_for_the_order_and_then_points_at_its_target_number(): void
    {
        $this->receipt(['refNum' => 'PO202603200001', 'transType' => 'Purchase Order', 'linkGoodsDeliveryNum' => null]);

        $this->assertSame(
            ['Purchase order PO202603200001 has not been sent to db2 yet: send it first, then validate again.'],
            $this->pullAndValidate()->block_reasons,
        );

        SyncDocument::query()->create([
            'document_type' => SyncDocumentType::PurchaseOrder,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'source_number' => 'PO202603200001',
            'payload' => ['number' => 'PO202603200001'],
            'payload_hash' => hash('sha256', 'PO202603200001'),
            'status' => SyncDocumentStatus::Synced,
            'target_number' => 'PO-DB2-0001',
            'pulled_at' => now(),
        ]);

        $this->sync(SyncStep::Validate);
        $document = SyncDocument::query()->where('source_number', self::NUMBER)->sole();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame('PO-DB2-0001', $document->resolved_payload['referenceNumber'] ?? null);
    }

    #[Test]
    public function assets_expiry_batches_cost_centers_and_projects_are_not_carried_yet(): void
    {
        $this->receipt([
            'goodsReceiptAssetModel' => [['ID' => 1, 'assetID' => 'AST-01', 'goodsReceiptNum' => self::NUMBER, 'productDetailID' => 501]],
            'expirations' => [['ID' => 1, 'expiredDate' => '2026-06-01', 'goodsReceiptNum' => self::NUMBER, 'productDetailID' => 501, 'qty' => 20]],
            'costCenterID' => 4,
            'costCenterName' => 'Dapur',
            'projectID' => 6,
            'projectName' => 'Renovasi',
        ]);

        $document = $this->pullAndValidate();

        $this->assertSame([
            'Asset receipts are not synced.',
            'Expiry batches are not synced yet.',
            'Cost center "Dapur": matching cost centers in db2 is not supported yet.',
            'Project "Renovasi": matching projects in db2 is not supported yet.',
        ], $document->block_reasons);
    }

    #[Test]
    public function a_quantity_of_zero_or_less_is_blocked(): void
    {
        $this->firstLine(['qty' => 0]);

        $document = $this->pullAndValidate();

        $this->assertSame(['Line 1: the quantity must be more than zero.'], $document->block_reasons);
    }

    // ---------------------------------------------------------------- push

    #[Test]
    public function a_ready_receipt_is_created_from_the_targets_delivery_and_authorized_like_the_source(): void
    {
        $this->receipt(['statusID' => 5, 'statusName' => 'Received']);
        $this->pullAndValidate();

        $run = $this->sync(SyncStep::Push);
        $document = SyncDocument::query()->where('source_number', self::NUMBER)->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentStatus::Approved, $document->status);
        $this->assertSame('GR-DB2-0001', $document->target_number);
        $this->assertSame(['GR-DB2-0001'], $this->authorized);

        $this->assertSame([[
            'path' => self::TARGET_DELIVERY,
            'body' => [
                'goodsReceiptDate' => '2026-03-22',
                'locationID' => 3000,
                'additionalInfo' => 'Partial [SYNC default: '.self::NUMBER.']',
                'flagImportDoc' => 0,
                'goodsReceiptDetail' => [
                    ['productDetailID' => 9001, 'productID' => 900, 'qty' => 20],
                ],
            ],
        ]], $this->created);
    }

    /**
     * The vendor documents the receipt number as "left empty on create": a
     * create that answers without it cannot be told from one that failed
     * after saving, so the send is left for an operator to settle.
     */
    #[Test]
    public function a_create_that_answers_without_a_number_is_unconfirmed(): void
    {
        $this->createResult = ['goodsReceiptNum' => ''];
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $this->assertSame(SyncDocumentStatus::Unconfirmed, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->status);
        $this->assertSame([], $this->authorized);
    }
}
