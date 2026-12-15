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
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Master sync of customer prices from db1 (default) to db2 (ADR-036,
 * TODO-master-sync.md Phase M4).
 *
 * A price is keyed by customer name, product code, unit, currency and price
 * date: what both sides' lists carry. The source is read from its list only.
 * The target's customer is matched by name, its product detail by code and
 * unit, its currency by name or sign.
 */
class CustomerPricelistMasterSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const KEY = 'pt serlok mulyosari|SL00048|pcs|IDR|2026-11-01';

    /** @var list<array<string, mixed>> */
    private array $sourceRows = [];

    /** @var list<array<string, mixed>> */
    private array $targetRows = [];

    /** @var list<array<string, mixed>> */
    private array $targetCustomers = [];

    /** @var list<array<string, mixed>> */
    private array $targetCurrencies = [];

    /** @var list<array<string, mixed>> */
    private array $targetProducts = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    private array $targetWrites = [];

    /** Whether the target lists a created price afterwards. */
    private bool $createShowsUp = true;

    private int $nextTargetId = 900;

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

        $this->targetCustomers = [
            ['customerID' => 70, 'customerName' => 'PT  Serlok Mulyosari', 'customerCode' => 'C-007', 'flagActive' => 1],
        ];
        $this->targetCurrencies = [
            ['currencyID' => 10, 'currencyName' => 'Rupiah', 'currencySign' => 'IDR'],
        ];
        $this->targetProducts = [
            ['productID' => 500, 'productCode' => 'sl00048', 'productName' => 'Nata de Coco', 'flagActive' => 1, 'units' => [
                ['productDetailID' => 5001, 'uomName' => 'pcs', 'flagActive' => 1],
                ['productDetailID' => 5002, 'uomName' => 'box', 'flagActive' => 1],
            ]],
        ];

        $this->fakeEsb();
    }

    private function fakeEsb(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if (str_starts_with($url, self::SOURCE_HOST)) {
                if ($request->method() !== 'GET' || ! str_ends_with($path, '/customer-pricelist')) {
                    throw new RuntimeException('Only the source price list may be read: '.$request->method().' '.$url);
                }

                return Http::response($this->listEnvelope($this->sourceRows, $query));
            }

            if (! str_starts_with($url, self::TARGET_HOST)) {
                throw new RuntimeException('Unexpected host: '.$url);
            }

            $this->assertSame('Bearer token-db2', $request->header('Authorization')[0] ?? null);
            $path = substr($path, strlen('/db2-core'));

            if ($request->method() === 'GET') {
                return Http::response(match (true) {
                    $path === '/customer-pricelist' => $this->listEnvelope($this->targetRows, $query),
                    $path === '/customer' => $this->listEnvelope($this->targetCustomers, $query),
                    $path === '/common/currency/active' => $this->ok($this->targetCurrencies),
                    $path === '/product/list' => $this->listEnvelope(array_values(array_map(
                        static fn (array $product): array => array_diff_key($product, ['units' => true]),
                        array_filter($this->targetProducts, static fn (array $product): bool => str_contains(strtoupper($product['productCode']), strtoupper((string) ($query['productCode'] ?? '')))),
                    )), $query),
                    preg_match('#^/product/(\d+)$#', $path, $match) === 1 => $this->ok($this->productDetail((int) $match[1])),
                    default => throw new RuntimeException('Unexpected target read: '.$url),
                });
            }

            $body = $request->data();
            $this->targetWrites[] = ['method' => $request->method(), 'path' => $path, 'body' => $body];

            if ($request->method() === 'POST' && $this->createShowsUp) {
                foreach ($body['formDetail'] as $line) {
                    $this->targetRows[] = $this->targetRow($this->nextTargetId++, [
                        'price' => $line['price'],
                        'priceDate' => $body['priceDate'],
                        'expireDate' => $body['expireDate'],
                    ]);
                }
            }

            if ($request->method() === 'PATCH') {
                $id = (int) basename($path);

                foreach ($this->targetRows as $index => $row) {
                    if ($row['ID'] === $id) {
                        $this->targetRows[$index]['price'] = $body['price'];
                        $this->targetRows[$index]['expireDate'] = $body['expireDate'];
                    }
                }
            }

            return Http::response($this->ok(null));
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function productDetail(int $productId): array
    {
        foreach ($this->targetProducts as $product) {
            if ($product['productID'] === $productId) {
                return [...array_diff_key($product, ['units' => true]), 'productDetails' => $product['units']];
            }
        }

        throw new RuntimeException('Unknown product '.$productId);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function listEnvelope(array $rows, array $query): array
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

    /**
     * A price for PT Serlok Mulyosari of Nata de Coco per PCS in IDR from
     * 1 November 2026, unless the overrides say otherwise.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function sourceRow(int $id, array $overrides = []): array
    {
        return [
            'ID' => $id,
            'customerName' => 'PT Serlok Mulyosari',
            'productCode' => 'SL00048',
            'productName' => 'Nata de Coco',
            'uomName' => 'PCS',
            'currencyName' => 'IDR',
            'price' => 12500.5,
            'priceDate' => '2026-11-01',
            'expireDate' => '2026-12-31',
            ...$overrides,
        ];
    }

    /**
     * The same price as db2 lists it.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function targetRow(int $id, array $overrides = []): array
    {
        return $this->sourceRow($id, ['customerName' => 'PT  Serlok Mulyosari', 'productCode' => 'sl00048', 'uomName' => 'pcs', ...$overrides]);
    }

    private function startRun(SyncMasterStep $step): SyncMasterRun
    {
        $run = app(StartMasterSyncRun::class)->start($step, SyncMasterType::CustomerPricelist, 'default', 'db2', [], null);
        $this->assertNotNull($run);

        return $run;
    }

    private function pull(): SyncMasterRun
    {
        $run = $this->startRun(SyncMasterStep::Pull);
        app(PullSyncMasters::class)->handle($run);

        return $run->refresh();
    }

    private function compare(): SyncMasterRun
    {
        $run = $this->startRun(SyncMasterStep::Compare);
        app(CompareSyncMasters::class)->handle($run);

        return $run->refresh();
    }

    private function record(string $key = self::KEY): SyncMasterRecord
    {
        return SyncMasterRecord::query()->where('source_key', $key)->firstOrFail();
    }

    // ---- Pull -----------------------------------------------------------

    #[Test]
    public function a_pull_keys_each_price_by_customer_product_unit_currency_and_date_from_the_list_alone(): void
    {
        $this->sourceRows = [
            $this->sourceRow(31),
            $this->sourceRow(32, ['priceDate' => '2027-01-01', 'price' => 13000]),
        ];

        $run = $this->pull();

        $this->assertSame(2, $run->counts['new']);
        $record = $this->record();
        $this->assertSame(SyncMasterType::CustomerPricelist, $record->master_type);
        $this->assertSame(31, $record->source_id);
        $this->assertSame('PT Serlok Mulyosari — SL00048 Nata de Coco (PCS, IDR) from 2026-11-01', $record->source_label);
        $this->assertSame(12500.5, $record->payload['price']);
        $this->assertTrue(SyncMasterRecord::query()->where('source_key', 'pt serlok mulyosari|SL00048|pcs|IDR|2027-01-01')->exists());
    }

    #[Test]
    public function two_source_rows_with_one_key_are_counted_and_the_first_is_kept(): void
    {
        $this->sourceRows = [
            $this->sourceRow(31),
            $this->sourceRow(33, ['price' => 99]),
        ];

        $run = $this->pull();
        $this->assertSame(1, $run->counts['new']);
        $this->assertSame(1, $run->counts['duplicate']);
        $this->assertSame(31, $this->record()->source_id);

        $again = $this->pull();
        $this->assertSame(1, $again->counts['unchanged']);
        $this->assertSame(0, $again->counts['repulled']);
        $this->assertTrue($this->record()->events()->where('event', 'source_duplicate')->exists());
    }

    // ---- Compare --------------------------------------------------------

    #[Test]
    public function a_price_db2_lacks_is_new_with_db2_s_customer_product_detail_and_currency(): void
    {
        $this->sourceRows = [$this->sourceRow(31)];
        $this->pull();

        $run = $this->compare();

        $this->assertSame(1, $run->counts['new']);
        $record = $this->record();
        $this->assertSame(SyncMasterComparison::New, $record->comparison);
        $this->assertSame(70, $record->draft['customerId']);
        $this->assertSame(5001, $record->draft['productDetailId']);
        $this->assertSame(10, $record->draft['currencyId']);
        $this->assertSame(12500.5, $record->draft['price']);
        $this->assertSame('2026-12-31', $record->draft['expireDate']);
        $this->assertSame([SyncMasterAction::Create], $record->availableActions());
    }

    #[Test]
    public function a_matched_price_differs_by_price_and_expire_date_only(): void
    {
        $this->sourceRows = [$this->sourceRow(31)];
        $this->targetRows = [$this->targetRow(77, ['price' => 12000, 'expireDate' => '2026-12-15'])];
        $this->pull();

        $this->compare();

        $record = $this->record();
        $this->assertSame(SyncMasterComparison::Different, $record->comparison);
        $this->assertSame(77, $record->target_id);
        $this->assertSame([
            ['field' => 'price', 'label' => 'Price', 'target' => '12000', 'source' => '12500.5'],
            ['field' => 'expireDate', 'label' => 'Expire date', 'target' => '2026-12-15', 'source' => '2026-12-31'],
        ], $record->differences);
        $this->assertSame([SyncMasterAction::Update, SyncMasterAction::Create], $record->availableActions());
    }

    #[Test]
    public function the_same_price_in_db2_is_same_and_two_are_ambiguous(): void
    {
        $this->sourceRows = [$this->sourceRow(31), $this->sourceRow(32, ['uomName' => 'BOX'])];
        $this->targetRows = [
            $this->targetRow(77, ['price' => '12500.50']),
            $this->targetRow(78, ['uomName' => 'box']),
            $this->targetRow(79, ['uomName' => 'Box']),
        ];
        $this->pull();

        $this->compare();

        $this->assertSame(SyncMasterComparison::Same, $this->record()->comparison);
        $ambiguous = $this->record('pt serlok mulyosari|SL00048|box|IDR|2026-11-01');
        $this->assertSame(SyncMasterComparison::Ambiguous, $ambiguous->comparison);
        $this->assertStringContainsString('db2 has 2 customer prices with this key', (string) ($ambiguous->block_reasons[0] ?? ''));
    }

    #[Test]
    public function every_reference_db2_lacks_is_a_block_reason(): void
    {
        $this->sourceRows = [$this->sourceRow(31, ['customerName' => 'CV Baru', 'productCode' => 'XX-1', 'currencyName' => 'SGD'])];
        $this->pull();

        $this->compare();

        $record = $this->record('cv baru|XX-1|pcs|SGD|2026-11-01');
        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame([
            'Customer "CV Baru": db2 has no active customer with this name. Sync the customer first.',
            'Product XX-1 (PCS): product XX-1 is not in db2.',
            'Currency "SGD": db2 has no active currency with this name or sign.',
        ], $record->block_reasons);
        $this->assertSame([], $record->availableActions());
    }

    #[Test]
    public function a_price_without_a_price_or_expire_date_is_blocked(): void
    {
        $this->sourceRows = [$this->sourceRow(31, ['price' => null, 'expireDate' => null])];
        $this->pull();

        $this->compare();

        $this->assertSame([
            'The price has no amount.',
            'The price has no expire date.',
        ], $this->record()->block_reasons);
    }

    // ---- Send -----------------------------------------------------------

    #[Test]
    public function create_posts_the_price_and_finds_its_new_id_in_db2(): void
    {
        $this->sourceRows = [$this->sourceRow(31)];
        $this->pull();
        $this->compare();
        $record = $this->record();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame([[
            'method' => 'POST',
            'path' => '/customer-pricelist',
            'body' => [
                'customerID' => 70,
                'currencyID' => 10,
                'priceDate' => '2026-11-01T00:00:00Z',
                'expireDate' => '2026-12-31T00:00:00Z',
                'formDetail' => [['productDetailID' => 5001, 'price' => 12500.5]],
            ],
        ]], $this->targetWrites);

        $record->refresh();
        $this->assertSame(SyncMasterStatus::Synced, $record->status);
        $this->assertSame(900, $record->target_id);
    }

    #[Test]
    public function a_create_db2_does_not_list_afterwards_is_unconfirmed(): void
    {
        $this->createShowsUp = false;
        $this->sourceRows = [$this->sourceRow(31)];
        $this->pull();
        $this->compare();
        $record = $this->record();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Unconfirmed, $result->outcome);
        $this->assertCount(1, $this->targetWrites);
        $this->assertSame(SyncMasterStatus::Unconfirmed, $record->refresh()->status);
    }

    #[Test]
    public function update_patches_the_matched_price_with_db2_s_references(): void
    {
        $this->sourceRows = [$this->sourceRow(31)];
        $this->targetRows = [$this->targetRow(77, ['price' => 12000])];
        $this->pull();
        $this->compare();
        $record = $this->record();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame([[
            'method' => 'PATCH',
            'path' => '/customer-pricelist/77',
            'body' => [
                'customerID' => 70,
                'currencyID' => 10,
                'priceDate' => '2026-11-01',
                'expireDate' => '2026-12-31',
                'productDetailID' => 5001,
                'price' => 12500.5,
            ],
        ]], $this->targetWrites);
        $this->assertSame(77, $record->refresh()->target_id);

        $this->compare();
        $this->assertSame(SyncMasterComparison::Same, $this->record()->comparison);
    }
}
