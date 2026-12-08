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
use Tests\Fixtures\CoreCoaAccount;
use Tests\Fixtures\CorePurchaseInvoice;
use Tests\TestCase;

/**
 * Purchase invoices (TODO-sync-transaksi.md Phase 5.3).
 *
 * B1 "match by code": the supplier by its code, the currency by its sign,
 * each product by its code and unit; cost accounts must be active on the
 * target. Each line points at the goods receipt (or purchase order) it is
 * invoiced from, so that document is sent first and its target number is
 * used. The create takes no branch: it follows the references.
 */
class PurchaseInvoiceSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const NUMBER = CorePurchaseInvoice::NUMBER;

    private const RECEIPT = 'GR202603250002';

    private const TARGET_RECEIPT = 'GR-DB2-0001';

    private const ORDER = 'PO202603200001';

    private const TARGET_ORDER = 'PO-DB2-0001';

    /**
     * @var array<string, array{suppliers: list<array<string, mixed>>, currencies: list<array<string, mixed>>, taxes: list<array<string, mixed>>, products: list<array<string, mixed>>, accounts: array<string, array<string, mixed>>}>
     */
    private array $esb = [];

    /** @var array<string, array<string, mixed>> */
    private array $invoices = [];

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
            'suppliers' => [['supplierID' => 14, 'supplierCode' => 'SBA', 'supplierName' => 'PT Sumber Air']],
            'currencies' => [['currencyID' => 1, 'currencyName' => 'Rupiah', 'currencySign' => 'IDR']],
            'taxes' => [['taxID' => 4, 'taxName' => 'PPh 23', 'taxRate' => 2, 'flagActive' => true]],
            'products' => [],
            'accounts' => [],
        ];

        $this->esb[self::TARGET_HOST] = [
            'suppliers' => [['supplierID' => 140, 'supplierCode' => 'sba', 'supplierName' => 'Sumber Air (DB2)']],
            'currencies' => [['currencyID' => 7, 'currencyName' => 'Rupiah Indonesia', 'currencySign' => 'idr']],
            'taxes' => [['taxID' => 40, 'taxName' => 'pph 23', 'taxRate' => 2, 'flagActive' => true]],
            'products' => [
                ['productID' => 900, 'productCode' => 'AIR_MINERAL', 'productName' => 'Air mineral', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 9010, 'uomName' => 'bottle', 'flagActive' => 1],
                ]],
            ],
            'accounts' => [
                '6100' => CoreCoaAccount::row('6100', 'Freight', 4, 1),
            ],
        ];

        $this->invoice();
        $this->sent(SyncDocumentType::GoodsReceipt, self::RECEIPT, self::TARGET_RECEIPT);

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

                if ($request->method() === 'POST' && str_ends_with($path, '/purchase/purchase-invoices')) {
                    $this->created[] = $request->data();

                    return Http::response([...CorePurchaseInvoice::writeEnvelope(), 'result' => ['purchaseInvoiceNum' => 'PI202603260099']]);
                }

                if ($request->method() === 'PATCH' && str_ends_with($path, '/authorize')) {
                    $this->authorized[] = basename(dirname($path));

                    return Http::response(CorePurchaseInvoice::writeEnvelope());
                }

                throw new RuntimeException('Unexpected write: '.$request->method().' '.$url);
            }

            if ($host === self::SOURCE_HOST && str_ends_with($path, '/purchase/purchase-invoices')) {
                $rows = [];

                foreach ($this->invoices as $detail) {
                    $rows[] = CorePurchaseInvoice::row([
                        'purchaseInvoiceNum' => $detail['purchaseInvoiceNum'],
                        'statusID' => $detail['statusID'],
                        'statusName' => $detail['printData']['statusName'],
                    ]);
                }

                return $this->ok(['count' => count($rows), 'data' => $rows, 'limit' => 100, 'next' => '', 'page' => 1, 'prev' => '']);
            }

            if ($host === self::SOURCE_HOST && preg_match('#/purchase/purchase-invoices/([^/]+)$#', $path, $match) === 1) {
                $detail = $this->invoices[rawurldecode($match[1])] ?? null;

                if ($detail === null) {
                    throw new RuntimeException('Unknown purchase invoice: '.$path);
                }

                return $this->ok($detail);
            }

            if (preg_match('#/accounting/coa/([^/]+)$#', $path, $match) === 1) {
                $account = $side['accounts'][rawurldecode($match[1])] ?? null;

                return $account === null
                    ? Http::response(CoreCoaAccount::notFoundResponse($path), 404)
                    : $this->ok($account);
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
                str_ends_with($path, '/supplier/list') => $side['suppliers'],
                str_ends_with($path, '/common/currency/active') => $side['currencies'],
                str_ends_with($path, '/tax/list') => $side['taxes'],
                default => throw new RuntimeException('Unexpected path: '.$path),
            });
        });
    }

    private function ok(mixed $result): PromiseInterface
    {
        return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $result, 'errors' => null]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(array $overrides = []): void
    {
        $this->invoices[self::NUMBER] = CorePurchaseInvoice::detail($overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function firstLine(array $overrides): void
    {
        $detail = $this->invoices[self::NUMBER];
        $detail['details'][0] = [...$detail['details'][0], ...$overrides];
        $this->invoices[self::NUMBER] = $detail;
    }

    private function sent(SyncDocumentType $type, string $number, string $targetNumber): void
    {
        SyncDocument::query()->create([
            'document_type' => $type,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'source_number' => $number,
            'payload' => ['number' => $number],
            'payload_hash' => hash('sha256', $number),
            'status' => SyncDocumentStatus::Approved,
            'target_number' => $targetNumber,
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
            'document_type' => SyncDocumentType::PurchaseInvoice,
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
    public function a_purchase_invoice_is_pulled_for_the_period_and_branches(): void
    {
        $run = $this->pull();
        $document = SyncDocument::query()->where('document_type', SyncDocumentType::PurchaseInvoice)->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame('2026-03-26', $document->source_date?->toDateString());
        $this->assertSame(3, $document->source_branch_id);
        $this->assertSame('Outlet Senopati', $document->source_branch_name);
        $this->assertSame('New', $document->source_status_name);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/purchase/purchase-invoices?')
            && str_contains($request->url(), 'dateFrom=2026-03-01')
            && str_contains($request->url(), 'branchIDs=3'));
    }

    #[Test]
    public function the_status_is_not_a_change_but_a_price_is(): void
    {
        $this->pull();
        $hash = SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash;

        $this->invoice(['statusID' => 3, 'printData' => ['statusName' => 'Authorized'], 'authorizedBy' => 'budi']);
        $this->pull();
        $this->assertSame($hash, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash);

        $this->firstLine(['price' => 5200]);
        $this->pull();
        $this->assertNotSame($hash, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash);
    }

    // ------------------------------------------------------------ validate

    #[Test]
    public function an_invoice_whose_references_all_match_is_ready_with_a_draft_in_target_ids(): void
    {
        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            'supplierId' => 140,
            'currencyId' => 7,
            'rate' => 1,
            'date' => '2026-03-26',
            'dueDate' => '2026-04-25',
            'lines' => [[
                'referenceNumber' => self::TARGET_RECEIPT,
                'productDetailId' => 9010,
                'qty' => 200,
                'qtyGoods' => 200,
                'price' => 5000,
                'discount' => 1000,
                'discountPercent' => 2.5,
                'taxId' => null,
                'taxRate' => 11,
                'vatValue' => 109890,
                'vatTotal' => 109890,
                'luxuryItem' => false,
                'poPrice' => 5000,
                'poDiscount' => 1000,
            ]],
            'costs' => [['accountNumber' => '6100', 'amount' => 50000]],
            'notes' => 'March supplies [SYNC default: '.self::NUMBER.']',
            'supplierInvoiceNumber' => 'INV/SUP/0331',
            'taxInvoiceNumber' => '010.000-26.00000001',
            'dueDays' => 30,
            'referenceTotal' => 1108890,
            'costTotal' => 50000,
            'total' => 1158890,
        ], $document->resolved_payload);
    }

    #[Test]
    public function an_invoice_whose_goods_receipt_is_not_sent_yet_waits_for_it(): void
    {
        SyncDocument::query()->where('document_type', SyncDocumentType::GoodsReceipt)->delete();

        $this->assertSame(
            ['Line 1: Goods receipt '.self::RECEIPT.' has not been sent to db2 yet: send it first, then validate again.'],
            $this->pullAndValidate()->block_reasons,
        );
    }

    #[Test]
    public function a_line_invoiced_straight_from_a_purchase_order_points_at_the_sent_order(): void
    {
        $this->firstLine(['refNum' => self::ORDER, 'purchaseNumber' => self::ORDER]);

        $this->assertSame(
            ['Line 1: Purchase order '.self::ORDER.' has not been sent to db2 yet: send it first, then validate again.'],
            $this->pullAndValidate()->block_reasons,
        );

        SyncDocument::query()->where('document_type', SyncDocumentType::PurchaseInvoice)->delete();
        $this->sent(SyncDocumentType::PurchaseOrder, self::ORDER, self::TARGET_ORDER);

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame(self::TARGET_ORDER, $document->resolved_payload['lines'][0]['referenceNumber'] ?? null);
    }

    #[Test]
    public function a_supplier_code_the_target_does_not_have_blocks_the_invoice(): void
    {
        $this->esb[self::TARGET_HOST]['suppliers'] = [];

        $this->assertSame(
            ['Supplier "PT Sumber Air" (code SBA): db2 has no active supplier with this code.'],
            $this->pullAndValidate()->block_reasons,
        );
    }

    #[Test]
    public function a_cost_account_the_target_does_not_have_blocks_the_invoice(): void
    {
        unset($this->esb[self::TARGET_HOST]['accounts']['6100']);

        $this->assertSame(['Cost 1: account 6100 is not in db2.'], $this->pullAndValidate()->block_reasons);
    }

    #[Test]
    public function an_extra_tax_is_matched_by_its_name_and_rate(): void
    {
        $this->firstLine(['taxID' => 4, 'taxName' => 'PPh 23', 'taxRate' => 2]);

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame(40, $document->resolved_payload['lines'][0]['taxId'] ?? null);

        $this->sync(SyncStep::Push);

        $this->assertSame(40, $this->created[0]['details'][0]['taxID'] ?? null);
    }

    #[Test]
    public function cost_centers_projects_and_unverified_details_are_not_matched_yet(): void
    {
        $this->invoice(['unverifiedDetails' => [['refNum' => 'GR1', 'total' => 1000]]]);
        $this->firstLine([
            'costCenterID' => 5,
            'costCenterName' => 'Bar',
            'projectID' => 6,
            'projectName' => 'Renovasi',
        ]);

        $this->assertSame([
            'The invoice has unverified payable lines: syncing them is not supported yet.',
            'Line 1: cost center "Bar": matching cost centers in db2 is not supported yet.',
            'Line 1: project "Renovasi": matching projects in db2 is not supported yet.',
        ], $this->pullAndValidate()->block_reasons);
    }

    #[Test]
    public function line_amounts_the_vendor_refuses_are_blocked(): void
    {
        $this->firstLine(['qty' => 0, 'qtyGoods' => 0, 'price' => -1, 'discountPercent' => 120]);

        $this->assertSame([
            'Line 1: the quantity must be more than zero.',
            'Line 1: the received quantity must be more than zero.',
            'Line 1: the price cannot be below zero.',
            'Line 1: the discount percentage must be between 0 and 100.',
        ], $this->pullAndValidate()->block_reasons);
    }

    // ---------------------------------------------------------------- push

    #[Test]
    public function a_ready_invoice_is_created_with_target_ids_and_authorized_like_the_source(): void
    {
        $this->invoice(['statusID' => 3, 'printData' => ['statusName' => 'Authorized']]);
        $this->pullAndValidate();

        $run = $this->sync(SyncStep::Push);
        $document = SyncDocument::query()->where('source_number', self::NUMBER)->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentStatus::Approved, $document->status);
        $this->assertSame('PI202603260099', $document->target_number);
        $this->assertSame(['PI202603260099'], $this->authorized);

        $this->assertSame([[
            'purchaseInvoiceDate' => '2026-03-26',
            'purchaseInvoiceDueDate' => '2026-04-25',
            'supplierID' => 140,
            'currencyID' => 7,
            'rate' => 1,
            'additionalInfo' => 'March supplies [SYNC default: '.self::NUMBER.']',
            'details' => [[
                'refNum' => self::TARGET_RECEIPT,
                'productDetailID' => 9010,
                'qty' => 200,
                'qtyGoods' => 200,
                'price' => 5000,
                'discount' => 1000,
                'discountPercent' => 2.5,
                'flagLuxuryItem' => 0,
                'taxRate' => 11,
                'vatValue' => 109890,
                'vatTotal' => 109890,
                'poPrice' => 5000,
                'poDiscount' => 1000,
            ]],
            'costs' => [['coaNo' => '6100', 'amount' => 50000]],
            'supplierInvoiceNum' => 'INV/SUP/0331',
            'vatInvoiceNum' => '010.000-26.00000001',
            'dueDay' => 30,
            'referenceTotal' => 1108890,
            'costTotal' => 50000,
            'invoiceTotal' => 1158890,
        ]], $this->created);
    }

    #[Test]
    public function a_new_invoice_at_the_source_stays_a_draft_on_the_target(): void
    {
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $this->assertSame(SyncDocumentStatus::Synced, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->status);
        $this->assertSame([], $this->authorized);
    }
}
