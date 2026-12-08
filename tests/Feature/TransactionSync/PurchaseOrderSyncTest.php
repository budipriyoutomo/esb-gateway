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
use Tests\Fixtures\CorePurchaseOrder;
use Tests\TestCase;

/**
 * Purchase orders (TODO-sync-transaksi.md Phase 5.3).
 *
 * B1 "match by code": the branch by its code, the supplier by its code, the
 * currency by its sign, each product by its code and unit. An order raised
 * from purchase requests points at the target numbers of those requests, so
 * they are sent first. Prices, discounts and VAT are copied as the source
 * has them.
 */
class PurchaseOrderSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const NUMBER = CorePurchaseOrder::NUMBER;

    private const REQUEST = 'PR202603180002';

    private const TARGET_REQUEST = 'PR-DB2-0001';

    /**
     * @var array<string, array{branches: list<array<string, mixed>>, suppliers: list<array<string, mixed>>, currencies: list<array<string, mixed>>, products: list<array<string, mixed>>}>
     */
    private array $esb = [];

    /** @var array<string, array<string, mixed>> */
    private array $orders = [];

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
            'branches' => [['branchID' => 3, 'branchName' => 'Outlet Senopati', 'branchCode' => 'SNP']],
            'suppliers' => [['supplierID' => 14, 'supplierCode' => 'SBA', 'supplierName' => 'PT Sumber Air']],
            'currencies' => [['currencyID' => 1, 'currencyName' => 'Rupiah', 'currencySign' => 'IDR']],
            'products' => [],
        ];

        $this->esb[self::TARGET_HOST] = [
            'branches' => [['branchID' => 30, 'branchName' => 'Senopati (DB2)', 'branchCode' => 'snp']],
            'suppliers' => [['supplierID' => 140, 'supplierCode' => 'sba', 'supplierName' => 'Sumber Air (DB2)']],
            'currencies' => [['currencyID' => 7, 'currencyName' => 'Rupiah Indonesia', 'currencySign' => 'idr']],
            'products' => [
                ['productID' => 900, 'productCode' => 'AIR_MINERAL', 'productName' => 'Air mineral', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 9010, 'uomName' => 'bottle', 'flagActive' => 1],
                ]],
            ],
        ];

        $this->order();
        $this->requestSent();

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

                if ($request->method() === 'POST' && str_ends_with($path, '/purchase/purchase-order')) {
                    $this->created[] = $request->data();

                    return Http::response([...CorePurchaseOrder::writeEnvelope(), 'result' => ['purchaseNum' => 'PO202603200099']]);
                }

                if ($request->method() === 'PATCH' && str_ends_with($path, '/authorize')) {
                    $this->authorized[] = basename(dirname($path));

                    return Http::response(CorePurchaseOrder::writeEnvelope());
                }

                throw new RuntimeException('Unexpected write: '.$request->method().' '.$url);
            }

            if ($host === self::SOURCE_HOST && str_ends_with($path, '/purchase/purchase-order')) {
                $rows = [];

                foreach ($this->orders as $detail) {
                    $rows[] = CorePurchaseOrder::row([
                        'purchaseNum' => $detail['purchaseNum'],
                        'branchID' => $detail['branchID'],
                        'branchName' => $detail['branchName'],
                        'statusID' => $detail['statusID'],
                        'statusName' => $detail['statusName'],
                    ]);
                }

                return $this->ok(['count' => count($rows), 'data' => $rows, 'limit' => 100, 'next' => '', 'page' => 1, 'prev' => '']);
            }

            if ($host === self::SOURCE_HOST && preg_match('#/purchase/purchase-order/([^/]+)$#', $path, $match) === 1) {
                $detail = $this->orders[rawurldecode($match[1])] ?? null;

                if ($detail === null) {
                    throw new RuntimeException('Unknown purchase order: '.$path);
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
                str_ends_with($path, '/supplier/list') => $side['suppliers'],
                str_ends_with($path, '/common/currency/active') => $side['currencies'],
                default => throw new RuntimeException('Unexpected path: '.$path),
            });
        });
    }

    private function ok(mixed $result): PromiseInterface
    {
        return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $result, 'errors' => null]);
    }

    /**
     * An order at Outlet Senopati to PT Sumber Air for 200 bottles of
     * Air_mineral, raised from PR202603180002, with no cost center, unless
     * the overrides say otherwise.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function order(array $overrides = [], string $number = self::NUMBER): void
    {
        $this->orders[$number] = CorePurchaseOrder::detail([
            'purchaseNum' => $number,
            'costCenterID' => 0,
            'costCenterName' => '',
            ...$overrides,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function firstLine(array $overrides): void
    {
        $detail = $this->orders[self::NUMBER];
        $detail['purchaseDetails'][0] = [...$detail['purchaseDetails'][0], ...$overrides];
        $this->orders[self::NUMBER] = $detail;
    }

    private function requestSent(): void
    {
        SyncDocument::query()->create([
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'source_number' => self::REQUEST,
            'payload' => ['number' => self::REQUEST],
            'payload_hash' => hash('sha256', self::REQUEST),
            'status' => SyncDocumentStatus::Approved,
            'target_number' => self::TARGET_REQUEST,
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
            'document_type' => SyncDocumentType::PurchaseOrder,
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
    public function a_purchase_order_is_pulled_for_the_period_and_branches(): void
    {
        $run = $this->pull();
        $document = SyncDocument::query()->where('document_type', SyncDocumentType::PurchaseOrder)->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame('2026-03-20', $document->source_date?->toDateString());
        $this->assertSame(3, $document->source_branch_id);
        $this->assertSame('Outlet Senopati', $document->source_branch_name);
        $this->assertSame('New', $document->source_status_name);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/purchase/purchase-order?')
            && str_contains($request->url(), 'dateFrom=2026-03-01')
            && str_contains($request->url(), 'branchIDs=3'));
    }

    #[Test]
    public function the_status_is_not_a_change_but_a_price_is(): void
    {
        $this->pull();
        $hash = SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash;

        $this->order(['statusID' => 3, 'statusName' => 'Authorized', 'authorizedBy' => 'budi']);
        $this->pull();
        $this->assertSame($hash, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash);

        $this->firstLine(['price' => 5200]);
        $this->pull();
        $this->assertNotSame($hash, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash);
    }

    // ------------------------------------------------------------ validate

    #[Test]
    public function an_order_whose_references_all_match_is_ready_with_a_draft_in_target_ids(): void
    {
        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            'branchId' => 30,
            'supplierId' => 140,
            'currencyId' => 7,
            'rate' => 1,
            'date' => '2026-03-20',
            'requiredDate' => '2026-03-25',
            'lines' => [[
                'productDetailId' => 9010,
                'qty' => 200,
                'price' => 5000,
                'discount' => 1000,
                'discountPercent' => 2.5,
                'vat' => true,
                'vatValue' => 109890,
                'dppValue' => 999000,
                'notes' => 'Cold storage',
            ]],
            'notes' => 'Weekly water order [SYNC default: '.self::NUMBER.']',
            'footNote' => 'Deliver before 10:00',
            'dueDays' => 30,
            'importDocument' => false,
            'purchaseRequestNumbers' => [self::TARGET_REQUEST],
        ], $document->resolved_payload);
    }

    #[Test]
    public function an_order_whose_purchase_request_is_not_sent_yet_waits_for_it(): void
    {
        SyncDocument::query()->where('document_type', SyncDocumentType::PurchaseRequest)->delete();

        $document = $this->pullAndValidate();

        $this->assertSame(
            ['Purchase request '.self::REQUEST.' has not been sent to db2 yet: send it first, then validate again.'],
            $document->block_reasons,
        );
    }

    #[Test]
    public function an_order_of_several_requests_waits_for_each_and_one_of_none_is_ready(): void
    {
        $this->order(['purchaseRequestNums' => self::REQUEST.', PR202603180003']);

        $this->assertSame(
            ['Purchase request PR202603180003 has not been sent to db2 yet: send it first, then validate again.'],
            $this->pullAndValidate()->block_reasons,
        );

        SyncDocument::query()->where('document_type', SyncDocumentType::PurchaseOrder)->delete();
        $this->order(['purchaseRequestNums' => '']);

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([], $document->resolved_payload['purchaseRequestNumbers'] ?? null);
    }

    #[Test]
    public function a_supplier_code_the_target_does_not_have_blocks_the_order(): void
    {
        $this->esb[self::TARGET_HOST]['suppliers'] = [];

        $this->assertSame(
            ['Supplier "PT Sumber Air" (code SBA): db2 has no active supplier with this code.'],
            $this->pullAndValidate()->block_reasons,
        );
    }

    #[Test]
    public function cost_centers_projects_and_supplier_branches_are_not_matched_yet(): void
    {
        $this->order([
            'costCenterID' => 5,
            'costCenterName' => 'Bar',
            'projectID' => 6,
            'projectName' => 'Renovasi',
            'supplierBranchID' => 2,
            'supplierBranchName' => 'Sumber Air Bekasi',
        ]);

        $this->assertSame([
            'Cost center "Bar": matching cost centers in db2 is not supported yet.',
            'Project "Renovasi": matching projects in db2 is not supported yet.',
            'Supplier branch "Sumber Air Bekasi": matching supplier branches in db2 is not supported yet.',
        ], $this->pullAndValidate()->block_reasons);
    }

    #[Test]
    public function line_amounts_the_vendor_refuses_and_a_product_twice_are_blocked(): void
    {
        $detail = $this->orders[self::NUMBER];
        $detail['purchaseDetails'][] = [...$detail['purchaseDetails'][0], 'price' => -1, 'discountPercent' => 120];
        $this->orders[self::NUMBER] = $detail;

        $this->assertSame([
            'Line 2: the price cannot be below zero.',
            'Line 2: the discount percentage must be between 0 and 100.',
            'Line 2: product Air_mineral (Bottle) is already on line 1.',
        ], $this->pullAndValidate()->block_reasons);
    }

    // ---------------------------------------------------------------- push

    #[Test]
    public function a_ready_order_is_created_with_target_ids_and_authorized_like_the_source(): void
    {
        $this->order(['statusID' => 3, 'statusName' => 'Authorized']);
        $this->pullAndValidate();

        $run = $this->sync(SyncStep::Push);
        $document = SyncDocument::query()->where('source_number', self::NUMBER)->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentStatus::Approved, $document->status);
        $this->assertSame('PO202603200099', $document->target_number);
        $this->assertSame(['PO202603200099'], $this->authorized);

        $this->assertSame([[
            'purchaseDate' => '2026-03-20',
            'requiredDate' => '2026-03-25',
            'branchID' => 30,
            'supplierID' => 140,
            'currencyID' => 7,
            'rate' => 1,
            'flagImportDoc' => 0,
            'additionalInfo' => 'Weekly water order [SYNC default: '.self::NUMBER.']',
            'purchaseDetails' => [[
                'productDetailID' => 9010,
                'qty' => 200,
                'price' => 5000,
                'discount' => 1000,
                'discountPercent' => 2.5,
                'vat' => 1,
                'vatValue' => 109890,
                'dppValue' => 999000,
                'notes' => 'Cold storage',
            ]],
            'footNote' => 'Deliver before 10:00',
            'dueDay' => 30,
            'purchaseRequestNums' => [self::TARGET_REQUEST],
        ]], $this->created);
    }

    #[Test]
    public function a_new_order_at_the_source_stays_a_draft_on_the_target(): void
    {
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $this->assertSame(SyncDocumentStatus::Synced, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->status);
        $this->assertSame([], $this->authorized);
    }
}
