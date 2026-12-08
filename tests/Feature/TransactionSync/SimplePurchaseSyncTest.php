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
use Tests\Fixtures\CoreSimplePurchase;
use Tests\TestCase;

/**
 * Simple purchases (TODO-sync-transaksi.md Phase 5.3).
 *
 * B1 "match by code": the branch by its code, the location by its name at
 * the target branch, the supplier by its code, the currency by its sign,
 * each product by its code and unit, a line's tax by its name and rate; the
 * cash account and cost accounts must be active on the target. The copy is
 * always created as a draft, then authorized like the other types.
 */
class SimplePurchaseSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const NUMBER = CoreSimplePurchase::NUMBER;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $esb = [];

    /** @var array<string, array<string, mixed>> */
    private array $purchases = [];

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
            'locations' => [['locationID' => 2, 'locationName' => 'Main store', 'branchID' => 3, 'flagActive' => 1]],
            'suppliers' => [['supplierID' => 14, 'supplierCode' => 'PSS', 'supplierName' => 'Pasar Santa']],
            'currencies' => [['currencyID' => 1, 'currencyName' => 'Rupiah', 'currencySign' => 'IDR']],
            'taxes' => [['taxID' => 2, 'taxName' => 'PPN 11%', 'taxRate' => 11, 'flagActive' => true]],
            'products' => [],
            'accounts' => [],
        ];

        $this->esb[self::TARGET_HOST] = [
            'branches' => [['branchID' => 30, 'branchName' => 'Senopati (DB2)', 'branchCode' => 'snp']],
            'locations' => [
                ['locationID' => 3000, 'locationName' => 'main store', 'branchID' => 30, 'flagActive' => 1],
                ['locationID' => 3001, 'locationName' => 'Main store', 'branchID' => 31, 'flagActive' => 1],
            ],
            'suppliers' => [['supplierID' => 140, 'supplierCode' => 'pss', 'supplierName' => 'Pasar Santa (DB2)']],
            'currencies' => [['currencyID' => 7, 'currencyName' => 'Rupiah Indonesia', 'currencySign' => 'idr']],
            'taxes' => [
                ['taxID' => 21, 'taxName' => 'PPN 11%', 'taxRate' => 12, 'flagActive' => true],
                ['taxID' => 20, 'taxName' => 'ppn 11%', 'taxRate' => 11, 'flagActive' => true],
            ],
            'products' => [
                ['productID' => 700, 'productCode' => 'CABAI_MERAH', 'productName' => 'Cabai merah', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 7020, 'uomName' => 'kg', 'flagActive' => 1],
                ]],
            ],
            'accounts' => [
                '1101' => CoreCoaAccount::row('1101', 'Kas', 4, 1),
                '6100' => CoreCoaAccount::row('6100', 'Parkir', 4, 2),
            ],
        ];

        $this->purchase();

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

                if ($request->method() === 'POST' && str_ends_with($path, '/purchase/simple-purchase')) {
                    $this->created[] = $request->data();

                    return Http::response([...CoreSimplePurchase::writeEnvelope(), 'result' => ['cashPurchaseNum' => 'CP202603200099']]);
                }

                if ($request->method() === 'PATCH' && str_ends_with($path, '/authorize')) {
                    $this->authorized[] = basename(dirname($path));

                    return Http::response(CoreSimplePurchase::writeEnvelope());
                }

                throw new RuntimeException('Unexpected write: '.$request->method().' '.$url);
            }

            if ($host === self::SOURCE_HOST && str_ends_with($path, '/purchase/simple-purchase')) {
                $rows = [];

                foreach ($this->purchases as $detail) {
                    if (isset($query['branchID']) && (int) $query['branchID'] !== $detail['branchID']) {
                        continue;
                    }

                    $rows[] = CoreSimplePurchase::row([
                        'cashPurchaseNum' => $detail['cashPurchaseNum'],
                        'statusID' => $detail['statusID'],
                        'statusName' => $detail['statusName'],
                    ]);
                }

                return $this->ok(['count' => count($rows), 'data' => $rows, 'limit' => 100, 'next' => '', 'page' => 1, 'prev' => '']);
            }

            if ($host === self::SOURCE_HOST && preg_match('#/purchase/simple-purchase/([^/]+)$#', $path, $match) === 1) {
                $detail = $this->purchases[rawurldecode($match[1])] ?? null;

                if ($detail === null) {
                    throw new RuntimeException('Unknown simple purchase: '.$path);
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
                str_ends_with($path, '/branch') => $side['branches'],
                str_ends_with($path, '/location/list') => $side['locations'],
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
     * A cash purchase at Outlet Senopati (Main store) from Pasar Santa of
     * 20 kg of Cabai_merah with PPN 11%, plus parking, paid from account 1101,
     * with no cost center, unless the overrides say otherwise.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function purchase(array $overrides = []): void
    {
        $this->purchases[self::NUMBER] = CoreSimplePurchase::detail([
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
        $detail = $this->purchases[self::NUMBER];
        $detail['simplePurchaseDetails'][0] = [...$detail['simplePurchaseDetails'][0], ...$overrides];
        $this->purchases[self::NUMBER] = $detail;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function sync(SyncStep $step, array $filters = []): SyncRun
    {
        $run = SyncRun::query()->create([
            'step' => $step,
            'document_type' => SyncDocumentType::SimplePurchase,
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
    public function a_simple_purchase_is_pulled_for_the_period_one_branch_at_a_time(): void
    {
        $run = $this->pull();
        $document = SyncDocument::query()->where('document_type', SyncDocumentType::SimplePurchase)->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame('2026-03-20', $document->source_date?->toDateString());
        $this->assertSame(3, $document->source_branch_id);
        $this->assertSame('Outlet Senopati', $document->source_branch_name);
        $this->assertSame('New', $document->source_status_name);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/purchase/simple-purchase?')
            && str_contains($request->url(), 'dateFrom=2026-03-01')
            && str_contains($request->url(), 'branchID=3'));
    }

    #[Test]
    public function the_status_and_payments_are_not_a_change_but_a_price_is(): void
    {
        $this->pull();
        $hash = SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash;

        $this->purchase(['statusID' => 3, 'statusName' => 'Authorized', 'authorizedBy' => 'budi', 'purchasePayments' => []]);
        $this->pull();
        $this->assertSame($hash, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash);

        $this->firstLine(['price' => 12500]);
        $this->pull();
        $this->assertNotSame($hash, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->payload_hash);
    }

    // ------------------------------------------------------------ validate

    #[Test]
    public function a_purchase_whose_references_all_match_is_ready_with_a_draft_in_target_ids(): void
    {
        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            'branchId' => 30,
            'locationId' => 3000,
            'supplierId' => 140,
            'currencyId' => 7,
            'rate' => 1,
            'date' => '2026-03-20',
            'paymentId' => 1,
            'lines' => [[
                'productDetailId' => 7020,
                'qty' => 20,
                'price' => 12000,
                'discount' => 1000,
                'discountPercent' => 2.5,
                'taxId' => 20,
                'taxRate' => 11,
                'vat' => 11,
                'vatValue' => 26290,
                'dppValue' => 239000,
                'luxuryItem' => false,
                'pricelistPrice' => 0,
                'notes' => 'Fresh',
            ]],
            'costs' => [['accountNumber' => '6100', 'amount' => 15000, 'notes' => 'Market parking']],
            'notes' => 'Market run [SYNC default: '.self::NUMBER.']',
            'cashAccountNumber' => '1101',
            'dueDate' => '2026-03-20',
            'dueDays' => 0,
            'supplierInvoiceNumber' => 'NOTA-0331',
        ], $document->resolved_payload);
    }

    #[Test]
    public function a_tax_the_target_does_not_have_with_the_same_rate_blocks_the_purchase(): void
    {
        $this->esb[self::TARGET_HOST]['taxes'] = [['taxID' => 21, 'taxName' => 'PPN 11%', 'taxRate' => 12, 'flagActive' => true]];

        $this->assertSame(
            ['Line 1: Tax "PPN 11%" (11%): db2 has no active tax with this name and rate.'],
            $this->pullAndValidate()->block_reasons,
        );
    }

    #[Test]
    public function a_location_the_target_branch_does_not_have_blocks_the_purchase(): void
    {
        $this->esb[self::TARGET_HOST]['locations'] = [];

        $this->assertSame(
            ['Location "Main store": db2 has no active location with this name for branch SNP.'],
            $this->pullAndValidate()->block_reasons,
        );
    }

    #[Test]
    public function a_cash_purchase_needs_its_cash_account_on_the_target(): void
    {
        unset($this->esb[self::TARGET_HOST]['accounts']['1101']);

        $this->assertSame(['Cash account: account 1101 is not in db2.'], $this->pullAndValidate()->block_reasons);

        SyncDocument::query()->delete();
        $this->purchase(['coaNo' => '']);

        $this->assertSame(['A cash purchase needs the cash account it is paid from.'], $this->pullAndValidate()->block_reasons);
    }

    #[Test]
    public function a_credit_purchase_sends_no_cash_account(): void
    {
        $this->purchase(['paymentID' => 2, 'paymentName' => 'Credit', 'coaNo' => '', 'dueDate' => 14, 'cashPurchaseDueDate' => '2026-04-03']);

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame(2, $document->resolved_payload['paymentId'] ?? null);
        $this->assertArrayHasKey('cashAccountNumber', $document->resolved_payload ?? []);
        $this->assertNull($document->resolved_payload['cashAccountNumber']);
        $this->assertSame(14, $document->resolved_payload['dueDays'] ?? null);
    }

    #[Test]
    public function cost_centers_projects_expiry_dates_and_unknown_payment_methods_are_not_carried(): void
    {
        $this->purchase([
            'costCenterID' => 5,
            'costCenterName' => 'Kitchen',
            'projectID' => 6,
            'projectName' => 'Renovasi',
            'paymentID' => 3,
            'simplePurchaseExpirations' => [['expiredDate' => '2026-04-01', 'productDetailID' => 702, 'qty' => 5]],
        ]);

        $this->assertSame([
            'Cost center "Kitchen": matching cost centers in db2 is not supported yet.',
            'Project "Renovasi": matching projects in db2 is not supported yet.',
            'The lines carry expiry dates: syncing them is not supported yet.',
            'The payment method is neither cash nor credit.',
        ], $this->pullAndValidate()->block_reasons);
    }

    #[Test]
    public function line_amounts_the_vendor_refuses_and_a_product_twice_are_blocked(): void
    {
        $detail = $this->purchases[self::NUMBER];
        $detail['simplePurchaseDetails'][] = [...$detail['simplePurchaseDetails'][0], 'qty' => 0, 'price' => -1, 'discountPercent' => 120, 'vatValue' => -5];
        $this->purchases[self::NUMBER] = $detail;

        $this->assertSame([
            'Line 2: the quantity must be more than zero.',
            'Line 2: the price cannot be below zero.',
            'Line 2: the discount percentage must be between 0 and 100.',
            'Line 2: the tax figures cannot be below zero.',
            'Line 2: product Cabai_merah (Kg) is already on line 1.',
        ], $this->pullAndValidate()->block_reasons);
    }

    #[Test]
    public function a_cost_account_the_target_does_not_have_blocks_the_purchase(): void
    {
        unset($this->esb[self::TARGET_HOST]['accounts']['6100']);

        $this->assertSame(['Cost 1: account 6100 is not in db2.'], $this->pullAndValidate()->block_reasons);
    }

    // ---------------------------------------------------------------- push

    #[Test]
    public function a_ready_purchase_is_created_as_a_draft_and_authorized_like_the_source(): void
    {
        $this->purchase(['statusID' => 3, 'statusName' => 'Authorized']);
        $this->pullAndValidate();

        $run = $this->sync(SyncStep::Push);
        $document = SyncDocument::query()->where('source_number', self::NUMBER)->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentStatus::Approved, $document->status);
        $this->assertSame('CP202603200099', $document->target_number);
        $this->assertSame(['CP202603200099'], $this->authorized);

        $this->assertSame([[
            'branchID' => 30,
            'locationID' => 3000,
            'supplierID' => 140,
            'currencyID' => 7,
            'rate' => 1,
            'cashPurchaseDate' => '2026-03-20',
            'paymentID' => 1,
            'mode' => 1,
            'flagDraft' => 1,
            'additionalInfo' => 'Market run [SYNC default: '.self::NUMBER.']',
            'simplePurchaseDetails' => [[
                'productDetailID' => 7020,
                'qty' => 20,
                'price' => 12000,
                'discount' => 1000,
                'discountPercent' => 2.5,
                'FlagLuxuryItem' => 0,
                'taxID' => 20,
                'taxRate' => 11,
                'vat' => 11,
                'vatValue' => 26290,
                'dppValue' => 239000,
                'pricelistPrice' => 0,
                'notes' => 'Fresh',
            ]],
            'simplePurchaseCosts' => [['coaNo' => '6100', 'amount' => 15000, 'notes' => 'Market parking']],
            'coaNo' => '1101',
            'cashPurchaseDueDate' => '2026-03-20',
            'dueDate' => 0,
            'supplierInvoiceNum' => 'NOTA-0331',
        ]], $this->created);
    }

    #[Test]
    public function a_purchase_of_costs_only_is_created_in_cost_mode(): void
    {
        $this->purchase(['simplePurchaseDetails' => []]);
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $this->assertSame(2, $this->created[0]['mode'] ?? null);
        $this->assertArrayNotHasKey('simplePurchaseDetails', $this->created[0]);
        $this->assertSame([['coaNo' => '6100', 'amount' => 15000, 'notes' => 'Market parking']], $this->created[0]['simplePurchaseCosts'] ?? null);
    }

    #[Test]
    public function a_new_purchase_at_the_source_stays_a_draft_on_the_target(): void
    {
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $this->assertSame(SyncDocumentStatus::Synced, SyncDocument::query()->where('source_number', self::NUMBER)->sole()->status);
        $this->assertSame([], $this->authorized);
    }
}
