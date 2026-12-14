<?php

namespace Tests\Feature\MasterSync;

use App\Actions\MasterSync\CompareSyncMasters;
use App\Actions\MasterSync\PullSyncMasters;
use App\Actions\MasterSync\SendSyncMaster;
use App\Actions\MasterSync\StartMasterSyncRun;
use App\Actions\MasterSync\SyncMasterSendOutcome;
use App\Models\EsbConnection;
use App\Models\SyncMasterRecord;
use App\Models\SyncMasterRun;
use App\Sync\Masters\SyncMasterAction;
use App\Sync\Masters\SyncMasterComparison;
use App\Sync\Masters\SyncMasterStatus;
use App\Sync\Masters\SyncMasterStep;
use App\Sync\Masters\SyncMasterType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Master sync of suppliers from db1 (default) to db2 (ADR-036,
 * TODO-master-sync.md M4).
 *
 * Owner decisions (2026-12-09): a contact's greeting id is copied as it is;
 * an update sends every bank account -- the source's, with the id of
 * the db2 account it matches by number, then db2's own -- so none is lost.
 * Owner decisions (2026-12-14): the payment is copied when it is 1 (cash) or
 * 2 (credit) -- db_prod refuses a supplier without one -- and any other
 * payment blocks the record; it is compared, and an update sends the source's.
 */
class SupplierMasterSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    /**
     * Each side: suppliers (details by id), supplier categories, active
     * accounts, product details (source browse) and products (target).
     *
     * @var array<string, array<string, mixed>>
     */
    private array $esb = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    private array $targetWrites = [];

    /** Whether db2 lists a created supplier afterwards. */
    private bool $createShowsUp = true;

    private bool $targetDetailFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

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

        $this->esb = [
            self::SOURCE_HOST => [
                'suppliers' => [10 => $this->supplier(10)],
                'productDetails' => [
                    ['productDetailID' => 501, 'productID' => 50, 'productCode' => 'BB-001', 'productName' => 'Beras Premium', 'uomName' => 'KG'],
                    ['productDetailID' => 502, 'productID' => 51, 'productCode' => 'BB-002', 'productName' => 'Beras Premium Wangi', 'uomName' => 'KG'],
                ],
            ],
            self::TARGET_HOST => [
                'suppliers' => [],
                'categories' => [['supplierCategoryID' => 50, 'supplierCategoryName' => 'bahan  pokok', 'flagActive' => 1]],
                'accounts' => ['2101', '1150'],
                'products' => [
                    ['productID' => 500, 'productCode' => 'bb-001', 'productName' => 'Beras Premium', 'flagActive' => 1, 'units' => [
                        ['productDetailID' => 5001, 'uomName' => 'kg', 'flagActive' => 1],
                    ]],
                ],
            ],
        ];

        Http::fake(function (Request $request) {
            $url = $request->url();
            $host = str_starts_with($url, self::SOURCE_HOST) ? self::SOURCE_HOST : (str_starts_with($url, self::TARGET_HOST) ? self::TARGET_HOST : null);

            if ($host === null) {
                throw new RuntimeException('Unexpected host: '.$url);
            }

            $path = substr((string) parse_url($url, PHP_URL_PATH), strlen((string) parse_url($host, PHP_URL_PATH)));
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $side = $this->esb[$host];

            if ($request->method() !== 'GET') {
                if ($host === self::SOURCE_HOST) {
                    throw new RuntimeException('Nothing may be written to the source: '.$request->method().' '.$url);
                }

                $body = $request->data();
                $this->targetWrites[] = ['method' => $request->method(), 'path' => $path, 'body' => $body];

                if ($request->method() === 'POST' && $this->createShowsUp) {
                    $this->esb[self::TARGET_HOST]['suppliers'][900] = $this->supplier(900, [
                        'supplierCode' => $body['supplierCode'] ?? '',
                        'supplierName' => $body['supplierName'],
                    ]);
                }

                return Http::response($this->ok($request->method() === 'POST' ? [] : null));
            }

            if ($path === '/supplier') {
                return Http::response($this->paged(array_values(array_map(static fn (array $supplier): array => [
                    'supplierID' => $supplier['supplierID'],
                    'supplierCode' => $supplier['supplierCode'],
                    'supplierName' => $supplier['supplierName'],
                    'supplierCategoryID' => $supplier['supplierCategoryID'],
                    'category' => $supplier['supplierCategoryName'],
                    'flagActive' => $supplier['flagActive'],
                ], $side['suppliers'])), $query));
            }

            if (preg_match('#^/supplier/(\d+)$#', $path, $match) === 1) {
                if ($host === self::TARGET_HOST && $this->targetDetailFails) {
                    return Http::response(['status' => 'fail', 'code' => 'EC03100099', 'message' => 'Internal error', 'result' => null, 'errors' => null], 500);
                }

                $supplier = $side['suppliers'][(int) $match[1]] ?? null;

                return $supplier === null
                    ? Http::response(['status' => 'fail', 'code' => 'EC03100004', 'message' => 'Not Found', 'result' => null, 'errors' => null], 400)
                    : Http::response($this->ok($supplier));
            }

            if ($path === '/supplier/category/list') {
                return Http::response($this->paged($side['categories'], $query));
            }

            if ($path === '/product-detail/browse') {
                $name = strtolower((string) ($query['productName'] ?? ''));

                return Http::response($this->paged(array_values(array_filter(
                    $side['productDetails'],
                    static fn (array $row): bool => str_contains(strtolower($row['productName']), $name),
                )), $query));
            }

            if (preg_match('#^/accounting/coa/(.+)$#', $path, $match) === 1) {
                $coaNo = rawurldecode($match[1]);

                return in_array($coaNo, $side['accounts'], true)
                    ? Http::response($this->ok(['coaNo' => $coaNo, 'description' => 'Hutang', 'coaLevel' => 4, 'flagActive' => 1]))
                    : Http::response(['status' => 'fail', 'code' => 'EC03100004', 'message' => 'Not Found', 'result' => null, 'errors' => null], 400);
            }

            if ($path === '/product/list') {
                $code = strtoupper((string) ($query['productCode'] ?? ''));

                return Http::response($this->paged(array_values(array_map(
                    static fn (array $product): array => array_diff_key($product, ['units' => true]),
                    array_filter($side['products'], static fn (array $product): bool => str_contains(strtoupper($product['productCode']), $code)),
                )), $query));
            }

            if (preg_match('#^/product/(\d+)$#', $path, $match) === 1) {
                foreach ($side['products'] as $product) {
                    if ($product['productID'] === (int) $match[1]) {
                        return Http::response($this->ok([...array_diff_key($product, ['units' => true]), 'productDetails' => $product['units']]));
                    }
                }
            }

            throw new RuntimeException('Unexpected read: '.$url);
        });
    }

    /**
     * PT Sumber Pangan (SUP-001) as a detail, with one contact, one bank
     * account and one supplier product code, unless the overrides say otherwise.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function supplier(int $id, array $overrides = []): array
    {
        return [
            'supplierID' => $id,
            'supplierCode' => 'SUP-001',
            'supplierName' => 'PT Sumber Pangan',
            'supplierCategoryID' => 5,
            'supplierCategoryName' => 'Bahan Pokok',
            'address' => 'Jl. Pasar Baru 12',
            'city' => 'Jakarta',
            'state' => 'DKI Jakarta',
            'country' => 'Indonesia',
            'zipCode' => '10710',
            'phone1' => '021-555-0101',
            'phone2' => '',
            'fax' => '',
            'npwp' => '01.234.567.8-901.000',
            'notes' => '',
            'dueDate' => 30,
            'payableCoaNo' => '2101',
            'advancePurchaseCoaNo' => '1150',
            'paymentID' => 2,
            'vatSubject' => true,
            'lockVAT' => false,
            'flagInvoiceOnReceipt' => false,
            'isAnyTransaction' => true,
            'flagActive' => true,
            'supplierPic' => [[
                'picSupplierID' => 71,
                'picName' => 'Andi',
                'cellPhone' => '081234567890',
                'email' => 'andi@sumberpangan.test',
                'flagDefault' => true,
                'flagSendingPOEmail' => true,
                'greetingID' => 1,
            ]],
            'supplierBank' => [[
                'bankID' => 3,
                'bankName' => 'BCA',
                'bankAccountName' => 'PT Sumber Pangan',
                'bankAccountNumber' => '1234566789',
            ]],
            'supplierBankOy' => [],
            'supplierProduct' => [[
                'ID' => 90,
                'productDetailID' => 501,
                'productName' => 'Beras Premium',
                'externalProductCode' => 'SP-BRS-01',
                'uomName' => 'KG',
            ]],
            'imageAttachments' => [],
            'createdBy' => 'admin',
            'createdDate' => '2026-01-10 08:00:00',
            'editedBy' => '',
            'editedDate' => '',
            ...$overrides,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function paged(array $rows, array $query): array
    {
        $page = (int) ($query['page'] ?? 1);
        $limit = (int) ($query['limit'] ?? 20);

        return $this->ok([
            'count' => count($rows),
            'data' => array_slice($rows, ($page - 1) * $limit, $limit),
            'limit' => $limit,
            'next' => '',
            'page' => $page,
            'prev' => '',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ok(mixed $result): array
    {
        return ['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $result, 'errors' => null];
    }

    private function startRun(SyncMasterStep $step): SyncMasterRun
    {
        $run = app(StartMasterSyncRun::class)->start($step, SyncMasterType::Supplier, 'default', 'db2', [], null);
        $this->assertNotNull($run);

        return $run;
    }

    private function pull(): SyncMasterRun
    {
        $run = $this->startRun(SyncMasterStep::Pull);
        app(PullSyncMasters::class)->handle($run);

        return $run->refresh();
    }

    private function compare(): void
    {
        app(CompareSyncMasters::class)->handle($this->startRun(SyncMasterStep::Compare));
    }

    private function record(string $key = 'code:SUP-001'): SyncMasterRecord
    {
        return SyncMasterRecord::query()->where('master_type', SyncMasterType::Supplier)->where('source_key', $key)->firstOrFail();
    }

    private function compared(): SyncMasterRecord
    {
        $this->pull();
        $this->compare();

        return $this->record();
    }

    // ---- Pull -----------------------------------------------------------

    #[Test]
    public function a_pull_keys_suppliers_by_code_or_else_by_name_and_reads_each_detail(): void
    {
        $this->esb[self::SOURCE_HOST]['suppliers'][11] = $this->supplier(11, ['supplierCode' => '', 'supplierName' => 'CV  Tani Makmur']);

        $run = $this->pull();

        $this->assertSame(2, $run->counts['new']);
        $record = $this->record();
        $this->assertSame('PT Sumber Pangan (SUP-001)', $record->source_label);
        $this->assertSame(1, $record->payload['contacts'][0]['greetingId']);
        $this->assertSame(90, $record->payload['products'][0]['rowId']);
        $this->assertSame(11, $this->record('name:cv tani makmur')->source_id);
    }

    // ---- Compare --------------------------------------------------------

    #[Test]
    public function a_new_supplier_s_draft_names_db2_s_category_and_products_and_copies_the_payment(): void
    {
        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::New, $record->comparison, implode(' | ', $record->block_reasons ?? []));
        $this->assertSame(50, $record->draft['categoryId']);
        $this->assertSame(2, $record->draft['paymentMethodId']);
        $this->assertSame(1, $record->draft['contacts'][0]['greetingId']);
        $this->assertNull($record->draft['contacts'][0]['id']);
        $this->assertSame([[
            'rowId' => null,
            'productDetailId' => 5001,
            'productCode' => 'BB-001',
            'uomName' => 'KG',
            'productName' => 'Beras Premium',
            'supplierProductCode' => 'SP-BRS-01',
        ]], $record->draft['products']);
        $this->assertSame([SyncMasterAction::Create], $record->availableActions());
    }

    #[Test]
    public function every_reference_db2_lacks_is_a_block_reason(): void
    {
        $this->esb[self::TARGET_HOST]['categories'] = [];
        $this->esb[self::TARGET_HOST]['accounts'] = [];
        $this->esb[self::TARGET_HOST]['products'] = [];
        $this->esb[self::SOURCE_HOST]['suppliers'][10] = $this->supplier(10, [
            'advancePurchaseCoaNo' => '',
            'supplierPic' => [[...$this->supplier(10)['supplierPic'][0], 'greetingID' => 0]],
            'supplierProduct' => [
                ...$this->supplier(10)['supplierProduct'],
                ['ID' => 91, 'productDetailID' => 777, 'productName' => 'Gula Pasir', 'externalProductCode' => 'SP-GL', 'uomName' => 'KG'],
            ],
        ]);

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $reasons = implode("\n", $record->block_reasons ?? []);
        $this->assertStringContainsString('Supplier category "Bahan Pokok": db2 has no active supplier category with this name.', $reasons);
        $this->assertStringContainsString('Payable account: account 2101 is not in db2.', $reasons);
        $this->assertStringContainsString('The supplier has no advance purchase account; the ERP needs one.', $reasons);
        $this->assertStringContainsString('Contact "Andi" has no greeting.', $reasons);
        $this->assertStringContainsString('Product Beras Premium (KG): product BB-001 is not in db2.', $reasons);
        $this->assertStringContainsString('Product Gula Pasir (KG): product detail #777', $reasons);
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function paymentsThatCannotBeCopied(): array
    {
        return [
            'none' => [null, 'The supplier has no payment (1 cash or 2 credit); the ERP needs one.'],
            'zero' => [0, 'The supplier has no payment (1 cash or 2 credit); the ERP needs one.'],
            'another id' => [7, 'The supplier\'s payment id 7 is not 1 (cash) or 2 (credit), so it cannot be copied.'],
        ];
    }

    #[Test]
    #[DataProvider('paymentsThatCannotBeCopied')]
    public function a_payment_other_than_cash_or_credit_is_a_block_reason(mixed $paymentId, string $reason): void
    {
        $this->esb[self::SOURCE_HOST]['suppliers'][10] = $this->supplier(10, ['paymentID' => $paymentId]);

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame([$reason], $record->block_reasons);
    }

    #[Test]
    public function a_payment_change_at_the_source_is_a_change_to_the_record(): void
    {
        $this->pull();
        $this->esb[self::SOURCE_HOST]['suppliers'][10] = $this->supplier(10, ['paymentID' => 1]);

        $run = $this->pull();

        $this->assertSame(1, $run->counts['repulled'], json_encode($run->counts, JSON_THROW_ON_ERROR));
        $this->assertSame(1, $this->record()->payload['paymentMethodId']);
    }

    #[Test]
    public function a_matched_supplier_lists_the_fields_and_rows_an_update_would_change(): void
    {
        $this->esb[self::TARGET_HOST]['suppliers'][40] = $this->supplier(40, [
            'supplierCategoryID' => 50,
            'supplierCategoryName' => 'bahan  pokok',
            'dueDate' => 14,
            'paymentID' => 1,
            'supplierPic' => [[...$this->supplier(40)['supplierPic'][0], 'picSupplierID' => 410, 'cellPhone' => '0811']],
            'supplierBank' => [
                [...$this->supplier(40)['supplierBank'][0], 'bankID' => 420],
                ['bankID' => 421, 'bankName' => 'Mandiri', 'bankAccountName' => 'PT Sumber Pangan', 'bankAccountNumber' => '999'],
            ],
            'supplierProduct' => [[...$this->supplier(40)['supplierProduct'][0], 'ID' => 430, 'productDetailID' => 5001, 'externalProductCode' => 'OLD']],
        ]);

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Different, $record->comparison, implode(' | ', $record->block_reasons ?? []));
        $this->assertSame(40, $record->target_id);
        $fields = array_column($record->differences, 'field');
        $this->assertSame(['creditDays', 'paymentMethodId', 'contacts', 'products'], $fields);
        $payment = $record->differences[array_search('paymentMethodId', $fields, true)];
        $this->assertSame('Payment (1 cash, 2 credit)', $payment['label']);
        $this->assertSame('1', $payment['target']);
        $this->assertSame('2', $payment['source']);
        $this->assertSame([SyncMasterAction::Update, SyncMasterAction::Create], $record->availableActions());
    }

    // ---- Send -----------------------------------------------------------

    #[Test]
    public function create_posts_the_supplier_with_the_source_s_payment_and_finds_its_id(): void
    {
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame([[
            'method' => 'POST',
            'path' => '/supplier',
            'body' => [
                'supplierName' => 'PT Sumber Pangan',
                'supplierCode' => 'SUP-001',
                'supplierCategoryID' => 50,
                'address' => 'Jl. Pasar Baru 12',
                'city' => 'Jakarta',
                'state' => 'DKI Jakarta',
                'country' => 'Indonesia',
                'zipCode' => '10710',
                'phone1' => '021-555-0101',
                'npwp' => '01.234.567.8-901.000',
                'dueDate' => 30,
                'payableCoaNo' => '2101',
                'advancePurchaseCoaNo' => '1150',
                'paymentID' => 2,
                'vatSubject' => true,
                'lockVAT' => false,
                'flagInvoiceOnReceipt' => false,
                'supplierPic' => [[
                    'picName' => 'Andi',
                    'greetingID' => 1,
                    'cellPhone' => '081234567890',
                    'email' => 'andi@sumberpangan.test',
                    'flagDefault' => true,
                    'flagSendingPOEmail' => true,
                ]],
                'supplierBank' => [[
                    'bankName' => 'BCA',
                    'bankAccountName' => 'PT Sumber Pangan',
                    'bankAccountNumber' => '1234566789',
                ]],
                'supplierProduct' => [[
                    'productDetailID' => 5001,
                    'externalProductCode' => 'SP-BRS-01',
                ]],
            ],
        ]], $this->targetWrites);

        $this->assertSame(900, $record->refresh()->target_id);
        $this->assertSame(SyncMasterStatus::Synced, $record->status);
    }

    #[Test]
    public function the_erp_s_own_no_email_placeholder_passes_and_is_sent_as_no_email(): void
    {
        $this->esb[self::SOURCE_HOST]['suppliers'][10] = $this->supplier(10, [
            'supplierPic' => [[...$this->supplier(10)['supplierPic'][0], 'picName' => 'Admin', 'email' => '_@_._']],
        ]);
        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::New, $record->comparison, implode(' | ', $record->block_reasons ?? []));

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame('_@_._', $record->refresh()->draft['contacts'][0]['email']);
        // The ERP refuses "_@_._" on a write; its app stores it for an empty email.
        $this->assertArrayNotHasKey('email', $this->targetWrites[0]['body']['supplierPic'][0]);
    }

    #[Test]
    public function a_create_db2_does_not_list_afterwards_is_unconfirmed(): void
    {
        $this->createShowsUp = false;
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Unconfirmed, $result->outcome);
        $this->assertCount(1, $this->targetWrites);
    }

    #[Test]
    public function update_sends_the_source_s_payment_and_every_row_with_db2_s_ids(): void
    {
        $this->esb[self::TARGET_HOST]['suppliers'][40] = $this->supplier(40, [
            'supplierCategoryID' => 50,
            'dueDate' => 14,
            'paymentID' => 1,
            'supplierPic' => [
                [...$this->supplier(40)['supplierPic'][0], 'picSupplierID' => 410, 'picName' => 'andi'],
                ['picSupplierID' => 411, 'picName' => 'Budi', 'cellPhone' => '', 'email' => '', 'flagDefault' => true, 'flagSendingPOEmail' => false, 'greetingID' => 2],
            ],
            'supplierBank' => [
                [...$this->supplier(40)['supplierBank'][0], 'bankID' => 420, 'bankAccountNumber' => '1234-566-789'],
                ['bankID' => 421, 'bankName' => 'Mandiri', 'bankAccountName' => 'PT Sumber Pangan', 'bankAccountNumber' => '999'],
            ],
            'supplierProduct' => [[...$this->supplier(40)['supplierProduct'][0], 'ID' => 430, 'productDetailID' => 5001, 'externalProductCode' => 'OLD']],
        ]);
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertCount(1, $this->targetWrites);
        $write = $this->targetWrites[0];
        $this->assertSame('PATCH', $write['method']);
        $this->assertSame('/supplier/40', $write['path']);
        $this->assertSame(2, $write['body']['paymentID']);
        $this->assertSame(30, $write['body']['dueDate']);
        $this->assertSame([
            ['picSupplierID' => 410, 'picName' => 'Andi', 'greetingID' => 1, 'cellPhone' => '081234567890', 'email' => 'andi@sumberpangan.test', 'flagDefault' => true, 'flagSendingPOEmail' => true],
            ['picSupplierID' => 411, 'picName' => 'Budi', 'greetingID' => 2, 'flagDefault' => false, 'flagSendingPOEmail' => false],
        ], $write['body']['supplierPic']);
        $this->assertSame([
            ['bankID' => 420, 'bankName' => 'BCA', 'bankAccountName' => 'PT Sumber Pangan', 'bankAccountNumber' => '1234566789'],
            ['bankID' => 421, 'bankName' => 'Mandiri', 'bankAccountName' => 'PT Sumber Pangan', 'bankAccountNumber' => '999'],
        ], $write['body']['supplierBank']);
        $this->assertSame([
            ['ID' => 430, 'productDetailID' => 5001, 'externalProductCode' => 'SP-BRS-01'],
        ], $write['body']['supplierProduct']);
    }

    #[Test]
    public function an_update_whose_db2_supplier_cannot_be_read_sends_nothing(): void
    {
        $this->esb[self::TARGET_HOST]['suppliers'][40] = $this->supplier(40, ['supplierCategoryID' => 50, 'dueDate' => 14]);
        $record = $this->compared();
        $this->targetDetailFails = true;
        Cache::flush();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertContains($result->outcome, [SyncMasterSendOutcome::Stopped, SyncMasterSendOutcome::Stale]);
        $this->assertSame([], $this->targetWrites);
        $this->assertNotSame(SyncMasterStatus::Unconfirmed, $record->refresh()->status);
    }
}
