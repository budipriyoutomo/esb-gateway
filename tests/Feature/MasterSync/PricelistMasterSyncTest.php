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
use App\Models\SyncReferenceMapping;
use App\Sync\Masters\SyncMasterAction;
use App\Sync\Masters\SyncMasterComparison;
use App\Sync\Masters\SyncMasterStatus;
use App\Sync\Masters\SyncMasterStep;
use App\Sync\Masters\SyncMasterType;
use App\Sync\ReferenceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Master sync of supplier prices from db1 (default) to db2 (ADR-036,
 * TODO-master-sync.md Phase M4).
 *
 * A price is keyed by supplier code, product code, unit, currency sign and
 * price date. The source is read from its list; supplier codes and currency
 * signs come from each side's own lookup lists, so names may differ between
 * the two databases.
 *
 * A create proposes a temporary pricelist and authorizes it at once. An
 * update overwrites the matched active price (PUT /pricelist/{id}) after
 * checking that db2's id opens that very price.
 */
class PricelistMasterSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const KEY = 'SBA|BB-001|kg|IDR|2026-11-01';

    private const LABEL = 'PT Sumber Pangan — BB-001 Beras Premium (KG, IDR) from 2026-11-01';

    /** @var list<array<string, mixed>> */
    private array $sourceRows = [];

    /** @var list<array<string, mixed>> */
    private array $targetRows = [];

    /** @var array<string, array<string, mixed>> waiting proposals in db2 by number */
    private array $targetProposals = [];

    /**
     * Lookup lists per side.
     *
     * @var array<string, array{suppliers: list<array<string, mixed>>, currencies: list<array<string, mixed>>, branches: list<array<string, mixed>>}>
     */
    private array $lookups = [];

    /** @var list<array<string, mixed>> */
    private array $targetProducts = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    private array $targetWrites = [];

    /** Whether db2 lists a created proposal afterwards. */
    private bool $proposalShowsUp = true;

    /** Whether db2 refuses to authorize a proposal. */
    private bool $authorizeRefused = false;

    /** @var array<int, array<string, mixed>> what GET /pricelist/{id} answers instead of the row */
    private array $detailOverrides = [];

    private int $nextTargetId = 900;

    private int $nextProposal = 1;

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

        $this->lookups = [
            self::SOURCE_HOST => [
                'suppliers' => [['supplierID' => 10, 'supplierCode' => 'SBA', 'supplierName' => 'PT Sumber Pangan']],
                'currencies' => [['currencyID' => 1, 'currencyName' => 'Rupiah', 'currencySign' => 'IDR']],
                'branches' => [['branchID' => 3, 'branchName' => 'Outlet Senopati', 'branchCode' => 'SNP']],
            ],
            self::TARGET_HOST => [
                'suppliers' => [['supplierID' => 140, 'supplierCode' => 'sba', 'supplierName' => 'Sumber Pangan (DB2)']],
                'currencies' => [['currencyID' => 7, 'currencyName' => 'Rupiah Indonesia', 'currencySign' => 'idr']],
                'branches' => [['branchID' => 30, 'branchName' => 'Senopati (DB2)', 'branchCode' => 'snp']],
            ],
        ];
        $this->targetProducts = [
            ['productID' => 500, 'productCode' => 'bb-001', 'productName' => 'Beras Premium', 'flagActive' => 1, 'units' => [
                ['productDetailID' => 5001, 'uomName' => 'kg', 'flagActive' => 1],
                ['productDetailID' => 5002, 'uomName' => 'sak', 'flagActive' => 1],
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
                if ($request->method() !== 'GET') {
                    throw new RuntimeException('The source is never written: '.$request->method().' '.$url);
                }

                return Http::response(match (true) {
                    str_ends_with($path, '/pricelist') => $this->listEnvelope($this->sourceRows, $query),
                    default => $this->lookup(self::SOURCE_HOST, $path, $url),
                });
            }

            if (! str_starts_with($url, self::TARGET_HOST)) {
                throw new RuntimeException('Unexpected host: '.$url);
            }

            $this->assertSame('Bearer token-db2', $request->header('Authorization')[0] ?? null);
            $path = substr($path, strlen('/db2-core'));

            if ($request->method() === 'GET') {
                return Http::response(match (true) {
                    $path === '/pricelist' => $this->listEnvelope($this->targetRows, $query),
                    $path === '/pricelist/temp' => $this->listEnvelope(array_values(array_map(
                        static fn (array $proposal): array => array_diff_key($proposal, ['supplierID' => true, 'currencyID' => true, 'pricelistDetails' => true]),
                        array_filter($this->targetProposals, static fn (array $proposal): bool => (int) ($query['statusID'] ?? 38) === $proposal['statusID']),
                    )), $query),
                    preg_match('#^/pricelist/temp/([^/]+)$#', $path, $match) === 1 => $this->ok($this->targetProposals[rawurldecode($match[1])] ?? throw new RuntimeException('Unknown proposal '.$match[1])),
                    preg_match('#^/pricelist/(\d+)$#', $path, $match) === 1 => $this->priceDetail((int) $match[1]),
                    $path === '/product/list' => $this->listEnvelope(array_values(array_map(
                        static fn (array $product): array => array_diff_key($product, ['units' => true]),
                        array_filter($this->targetProducts, static fn (array $product): bool => str_contains(strtoupper($product['productCode']), strtoupper((string) ($query['productCode'] ?? '')))),
                    )), $query),
                    preg_match('#^/product/(\d+)$#', $path, $match) === 1 => $this->ok($this->productDetail((int) $match[1])),
                    default => $this->lookup(self::TARGET_HOST, $path, $url),
                });
            }

            $body = $request->data();
            $this->targetWrites[] = ['method' => $request->method(), 'path' => $path, 'body' => $body];

            if ($request->method() === 'POST' && $path === '/pricelist') {
                if ($this->proposalShowsUp) {
                    $this->propose($body);
                }

                return Http::response($this->ok(null));
            }

            if ($request->method() === 'PATCH' && preg_match('#^/pricelist/temp/([^/]+)/authorize$#', $path, $match) === 1) {
                if ($this->authorizeRefused) {
                    return Http::response([
                        'status' => 'fail', 'code' => 'EC03100003', 'message' => 'Validation Error', 'result' => null,
                        'errors' => [['attribute' => 'pricelistNum', 'field' => 'pricelistNum', 'code' => 'EC03100003', 'message' => 'You are not allowed to authorize']],
                    ], 400);
                }

                $this->authorize(rawurldecode($match[1]));

                return Http::response($this->ok(null));
            }

            if ($request->method() === 'PUT' && preg_match('#^/pricelist/(\d+)$#', $path, $match) === 1) {
                foreach ($this->targetRows as $index => $row) {
                    if ($row['ID'] === (int) $match[1]) {
                        $this->targetRows[$index] = [...$row,
                            'price' => $body['price'],
                            'priceDate' => $body['priceDate'],
                            'expireDate' => $body['expireDate'],
                            'applicableBranch' => $this->branchScope($body['branchIDs'] ?? []),
                        ];
                    }
                }

                return Http::response($this->ok(null));
            }

            throw new RuntimeException('Unexpected target write: '.$request->method().' '.$url);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function lookup(string $host, string $path, string $url): array
    {
        return $this->ok(match (true) {
            str_ends_with($path, '/supplier/list') => $this->lookups[$host]['suppliers'],
            str_ends_with($path, '/common/currency/active') => $this->lookups[$host]['currencies'],
            str_ends_with($path, '/branch') => $this->lookups[$host]['branches'],
            default => throw new RuntimeException('Unexpected read: '.$url),
        });
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function propose(array $body): string
    {
        $number = sprintf('TPL20261209%04d', $this->nextProposal++);

        $this->targetProposals[$number] = [
            'pricelistNum' => $number,
            'supplierID' => $body['supplierID'],
            'supplierName' => 'Sumber Pangan (DB2)',
            'currencyID' => $body['currencyID'],
            'currencyName' => 'idr',
            'priceDate' => $body['priceDate'],
            'expireDate' => $body['expireDate'],
            'statusID' => 38,
            'statusName' => 'Waiting For Approval',
            'applicableBranch' => $this->branchScope($body['branchIDs'] ?? []),
            'pricelistDetails' => array_map(static fn (array $line): array => [
                'productDetailID' => $line['productDetailID'],
                'productCode' => 'bb-001',
                'productName' => 'Beras Premium',
                'unitName' => 'kg',
                'price' => $line['price'],
                'lastPrice' => null,
            ], $body['pricelistDetails']),
        ];

        return $number;
    }

    private function authorize(string $number): void
    {
        $proposal = $this->targetProposals[$number] ?? throw new RuntimeException('Unknown proposal '.$number);
        unset($this->targetProposals[$number]);

        $supplierNames = array_column($this->lookups[self::TARGET_HOST]['suppliers'], 'supplierName', 'supplierID');

        foreach ($proposal['pricelistDetails'] as $line) {
            $this->targetRows[] = $this->targetRow($this->nextTargetId++, [
                'pricelistNum' => 'PL'.substr($number, 3),
                'supplierID' => $proposal['supplierID'],
                'supplierName' => $supplierNames[$proposal['supplierID']] ?? 'Sumber Pangan (DB2)',
                'productDetailID' => $line['productDetailID'],
                'price' => $line['price'],
                'priceDate' => $proposal['priceDate'],
                'expireDate' => $proposal['expireDate'],
                'applicableBranch' => $proposal['applicableBranch'],
            ]);
        }
    }

    /**
     * @param  list<int>  $branchIds
     * @return array<string, mixed>
     */
    private function branchScope(array $branchIds): array
    {
        if ($branchIds === []) {
            return ['type' => 'ALL', 'branches' => []];
        }

        return ['type' => 'SPECIFIC', 'branches' => array_map(
            static fn (int $id): array => ['branchID' => $id, 'branchCode' => 'snp', 'branchName' => 'Senopati (DB2)', 'flagActive' => 1],
            $branchIds,
        )];
    }

    /**
     * GET /pricelist/{id}: one price, as its list row describes it.
     *
     * @return array<string, mixed>
     */
    private function priceDetail(int $id): array
    {
        foreach ($this->targetRows as $row) {
            if ($row['ID'] === $id) {
                return $this->ok([
                    'supplierID' => $row['supplierID'],
                    'supplierName' => $row['supplierName'],
                    'currencyID' => $row['currencyID'],
                    'currencyName' => $row['currencyName'],
                    'productDetailID' => $row['productDetailID'],
                    'productCode' => $row['productCode'],
                    'productName' => $row['productName'],
                    'unitName' => $row['unit'],
                    'price' => $row['price'],
                    'priceDate' => $row['priceDate'],
                    'expireDate' => $row['expireDate'],
                    'applicableBranch' => $row['applicableBranch'],
                    ...($this->detailOverrides[$id] ?? []),
                ]);
            }
        }

        throw new RuntimeException('Unknown price '.$id);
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
     * PT Sumber Pangan's price of Beras Premium per KG in IDR from 1 November
     * 2026, for every branch, unless the overrides say otherwise.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function sourceRow(int $id, array $overrides = []): array
    {
        return [
            'ID' => $id,
            'pricelistNum' => 'PL202611010001',
            'productID' => 50,
            'productDetailID' => 501,
            'productCode' => 'BB-001',
            'productName' => 'Beras Premium',
            'uomID' => 4,
            'unit' => 'KG',
            'supplierID' => 10,
            'supplierName' => 'PT Sumber Pangan',
            'currencyID' => 1,
            'currencyName' => 'IDR',
            'price' => 14500.25,
            'priceDate' => '2026-11-01',
            'expireDate' => '2026-12-31',
            'applicableBranch' => ['type' => 'ALL', 'branches' => []],
            ...$overrides,
        ];
    }

    /**
     * The same price as db2 lists it: db2's own ids and names.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function targetRow(int $id, array $overrides = []): array
    {
        return $this->sourceRow($id, [
            'pricelistNum' => 'PL202611010077',
            'productID' => 500,
            'productDetailID' => 5001,
            'productCode' => 'bb-001',
            'unit' => 'kg',
            'supplierID' => 140,
            'supplierName' => 'Sumber Pangan (DB2)',
            'currencyID' => 7,
            'currencyName' => 'Rupiah Indonesia',
            ...$overrides,
        ]);
    }

    private function startRun(SyncMasterStep $step): SyncMasterRun
    {
        $run = app(StartMasterSyncRun::class)->start($step, SyncMasterType::Pricelist, 'default', 'db2', [], null);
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

    private function compared(): SyncMasterRecord
    {
        $this->pull();
        $this->compare();

        return $this->record();
    }

    // ---- Pull -----------------------------------------------------------

    #[Test]
    public function a_pull_keys_each_price_by_supplier_code_product_unit_currency_sign_and_date(): void
    {
        $this->sourceRows = [
            $this->sourceRow(31),
            $this->sourceRow(32, ['priceDate' => '2027-01-01', 'price' => 15000]),
        ];

        $run = $this->pull();

        $this->assertSame(2, $run->counts['new']);
        $record = $this->record();
        $this->assertSame(SyncMasterType::Pricelist, $record->master_type);
        $this->assertSame(31, $record->source_id);
        $this->assertSame(self::LABEL, $record->source_label);
        $this->assertSame('SBA', $record->payload['supplierCode']);
        $this->assertSame('IDR', $record->payload['currencySign']);
        $this->assertSame(14500.25, $record->payload['price']);
        $this->assertTrue(SyncMasterRecord::query()->where('source_key', 'SBA|BB-001|kg|IDR|2027-01-01')->exists());
    }

    #[Test]
    public function a_supplier_without_a_code_is_keyed_by_its_name(): void
    {
        $this->sourceRows = [$this->sourceRow(31, ['supplierID' => 11, 'supplierName' => 'CV  Lama'])];

        $this->pull();

        $this->assertTrue(SyncMasterRecord::query()->where('source_key', 'name:cv lama|BB-001|kg|IDR|2026-11-01')->exists());
    }

    // ---- Compare --------------------------------------------------------

    #[Test]
    public function a_price_db2_lacks_is_new_with_db2_s_supplier_product_detail_currency_and_branches(): void
    {
        $this->sourceRows = [
            $this->sourceRow(31),
            $this->sourceRow(32, ['unit' => 'SAK', 'applicableBranch' => ['type' => 'SPECIFIC', 'branches' => [
                ['branchID' => 3, 'branchCode' => 'SNP', 'branchName' => 'Outlet Senopati', 'flagActive' => 1],
            ]]]),
        ];
        $this->pull();

        $run = $this->compare();

        $this->assertSame(2, $run->counts['new']);
        $record = $this->record();
        $this->assertSame(SyncMasterComparison::New, $record->comparison);
        $this->assertSame(140, $record->draft['supplierId']);
        $this->assertSame(5001, $record->draft['productDetailId']);
        $this->assertSame(7, $record->draft['currencyId']);
        $this->assertSame([], $record->draft['branchIds']);
        $this->assertSame(14500.25, $record->draft['price']);
        $this->assertSame('2026-12-31', $record->draft['expireDate']);
        $this->assertSame([SyncMasterAction::Create], $record->availableActions());

        $specific = $this->record('SBA|BB-001|sak|IDR|2026-11-01');
        $this->assertSame(5002, $specific->draft['productDetailId']);
        $this->assertSame([30], $specific->draft['branchIds']);
    }

    #[Test]
    public function a_matched_price_differs_by_price_expire_date_and_branches(): void
    {
        $this->sourceRows = [$this->sourceRow(31)];
        $this->targetRows = [$this->targetRow(77, [
            'price' => 14000,
            'expireDate' => '2026-12-15',
            'applicableBranch' => $this->branchScope([30]),
        ])];

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Different, $record->comparison);
        $this->assertSame(77, $record->target_id);
        $this->assertSame([
            ['field' => 'price', 'label' => 'Price', 'target' => '14000', 'source' => '14500.25'],
            ['field' => 'expireDate', 'label' => 'Expire date', 'target' => '2026-12-15', 'source' => '2026-12-31'],
            ['field' => 'branches', 'label' => 'Branches', 'target' => 'Senopati (DB2)', 'source' => 'All branches'],
        ], $record->differences);
        $this->assertSame([SyncMasterAction::Update, SyncMasterAction::Create], $record->availableActions());
    }

    #[Test]
    public function the_same_price_in_db2_is_same_and_two_are_ambiguous(): void
    {
        $this->sourceRows = [$this->sourceRow(31), $this->sourceRow(32, ['unit' => 'SAK'])];
        $this->targetRows = [
            $this->targetRow(77, ['price' => '14500.2500']),
            $this->targetRow(78, ['unit' => 'sak', 'productDetailID' => 5002]),
            $this->targetRow(79, ['unit' => 'Sak', 'productDetailID' => 5002]),
        ];
        $this->pull();

        $this->compare();

        $this->assertSame(SyncMasterComparison::Same, $this->record()->comparison);
        $ambiguous = $this->record('SBA|BB-001|sak|IDR|2026-11-01');
        $this->assertSame(SyncMasterComparison::Ambiguous, $ambiguous->comparison);
    }

    #[Test]
    public function every_reference_db2_lacks_is_a_block_reason(): void
    {
        $this->lookups[self::TARGET_HOST]['suppliers'] = [];
        $this->lookups[self::TARGET_HOST]['currencies'] = [];
        $this->lookups[self::TARGET_HOST]['branches'] = [];
        $this->sourceRows = [$this->sourceRow(31, ['productCode' => 'XX-1', 'applicableBranch' => ['type' => 'SPECIFIC', 'branches' => [
            ['branchID' => 3, 'branchCode' => 'SNP', 'branchName' => 'Outlet Senopati', 'flagActive' => 1],
        ]]])];
        $this->pull();

        $this->compare();

        $record = $this->record('SBA|XX-1|kg|IDR|2026-11-01');
        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertCount(4, $record->block_reasons);
        $this->assertStringContainsString('Supplier "PT Sumber Pangan"', $record->block_reasons[0]);
        $this->assertStringContainsString('Product XX-1 (KG)', $record->block_reasons[1]);
        $this->assertStringContainsString('Currency', $record->block_reasons[2]);
        $this->assertStringContainsString('Outlet Senopati', $record->block_reasons[3]);
        $this->assertSame([], $record->availableActions());
    }

    #[Test]
    public function a_price_without_an_amount_or_expire_date_is_blocked(): void
    {
        $this->sourceRows = [$this->sourceRow(31, ['price' => null, 'expireDate' => ''])];

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame([
            'The price has no amount.',
            'The price has no expire date; db2 needs one to create or update it.',
        ], $record->block_reasons);
    }

    // ---- A supplier with no code at the source: matched by name ---------

    private const AROMA_KEY = 'name:aroma jaya|BB-001|kg|IDR|2026-11-01';

    /**
     * AROMA JAYA is active at the source with no supplier code (production,
     * 2026-12-14); db2 lists it with a code and different spacing.
     */
    private function aromaJaya(): void
    {
        $this->suppliers(self::SOURCE_HOST, [...$this->lookups[self::SOURCE_HOST]['suppliers'], ['supplierID' => 12, 'supplierCode' => '', 'supplierName' => 'AROMA JAYA']]);
        $this->suppliers(self::TARGET_HOST, [...$this->lookups[self::TARGET_HOST]['suppliers'], ['supplierID' => 150, 'supplierCode' => 'AJ-01', 'supplierName' => 'Aroma  Jaya']]);
        $this->sourceRows = [$this->sourceRow(31, ['supplierID' => 12, 'supplierName' => 'AROMA JAYA'])];
    }

    /**
     * @param  list<array<string, mixed>>  $suppliers
     */
    private function suppliers(string $host, array $suppliers): void
    {
        $this->lookups[$host] = [...$this->lookups[$host], 'suppliers' => $suppliers];
    }

    #[Test]
    public function a_supplier_without_a_code_is_matched_in_db2_by_its_name(): void
    {
        $this->aromaJaya();
        $this->pull();

        $this->compare();

        $record = $this->record(self::AROMA_KEY);
        $this->assertSame(SyncMasterComparison::New, $record->comparison, implode(' ', $record->block_reasons ?? []));
        $this->assertSame(150, $record->draft['supplierId']);

        // A name match is no code match: it is never remembered, so a
        // transaction sync still matches this supplier by code only (B1).
        $this->assertFalse(SyncReferenceMapping::query()->where('reference_type', ReferenceResolver::SUPPLIER)->where('source_key', '12')->exists());
    }

    #[Test]
    public function a_price_of_a_supplier_without_a_code_finds_db2_s_price_by_the_supplier_name(): void
    {
        $this->aromaJaya();
        $this->targetRows = [$this->targetRow(77, ['supplierID' => 150, 'supplierName' => 'Aroma Jaya', 'price' => 14500.25])];
        $this->pull();

        $this->compare();

        $record = $this->record(self::AROMA_KEY);
        $this->assertSame(SyncMasterComparison::Same, $record->comparison);
        $this->assertSame(77, $record->target_id);
    }

    #[Test]
    public function a_created_price_of_a_supplier_without_a_code_is_found_afterwards(): void
    {
        $this->aromaJaya();
        $this->pull();
        $this->compare();
        $record = $this->record(self::AROMA_KEY);

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame(150, $this->targetWrites[0]['body']['supplierID']);
        $this->assertSame(900, $record->refresh()->target_id);
    }

    #[Test]
    public function a_supplier_without_a_code_db2_has_no_or_two_of_by_name_is_blocked(): void
    {
        $this->aromaJaya();
        $this->suppliers(self::TARGET_HOST, [$this->lookups[self::TARGET_HOST]['suppliers'][0]]);
        $this->pull();

        $this->compare();

        $record = $this->record(self::AROMA_KEY);
        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame(
            'Supplier "AROMA JAYA" has no code at default, and db2 has no active supplier with this name. Sync the supplier first.',
            $record->block_reasons[0],
        );

        $this->suppliers(self::TARGET_HOST, [
            ...$this->lookups[self::TARGET_HOST]['suppliers'],
            ['supplierID' => 150, 'supplierCode' => 'AJ-01', 'supplierName' => 'Aroma Jaya'],
            ['supplierID' => 151, 'supplierCode' => 'AJ-02', 'supplierName' => 'AROMA JAYA'],
        ]);
        $this->compare();

        $this->assertSame(
            'Supplier "AROMA JAYA" has no code at default, and db2 has 2 active suppliers with this name.',
            $this->record(self::AROMA_KEY)->block_reasons[0],
        );
    }

    // ---- Send: create ---------------------------------------------------

    #[Test]
    public function create_proposes_the_price_authorizes_that_proposal_and_finds_its_id(): void
    {
        $this->sourceRows = [$this->sourceRow(31)];
        // Someone else's identical proposal, already waiting: never authorized by the sync.
        $older = $this->propose([
            'supplierID' => 140, 'currencyID' => 7, 'priceDate' => '2026-11-01', 'expireDate' => '2026-12-31',
            'branchIDs' => [], 'pricelistDetails' => [['productDetailID' => 5001, 'price' => 14500.25]],
        ]);
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame([
            [
                'method' => 'POST',
                'path' => '/pricelist',
                'body' => [
                    'supplierID' => 140,
                    'currencyID' => 7,
                    'priceDate' => '2026-11-01T00:00:00Z',
                    'expireDate' => '2026-12-31T00:00:00Z',
                    'branchIDs' => [],
                    'pricelistDetails' => [['productDetailID' => 5001, 'price' => 14500.25]],
                ],
            ],
            ['method' => 'PATCH', 'path' => '/pricelist/temp/TPL202612090002/authorize', 'body' => []],
        ], $this->targetWrites);
        $this->assertArrayHasKey($older, $this->targetProposals);

        $record->refresh();
        $this->assertSame(SyncMasterStatus::Synced, $record->status);
        $this->assertSame(900, $record->target_id);

        $this->compare();
        $this->assertSame(SyncMasterComparison::Same, $this->record()->comparison);
    }

    #[Test]
    public function a_proposal_db2_refuses_to_authorize_is_unconfirmed_and_named(): void
    {
        $this->authorizeRefused = true;
        $this->sourceRows = [$this->sourceRow(31)];
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Unconfirmed, $result->outcome);
        $this->assertStringContainsString('TPL202612090001', $result->message);
        $this->assertStringContainsString('You are not allowed to authorize', $result->message);
        $this->assertCount(2, $this->targetWrites);
        $record->refresh();
        $this->assertSame(SyncMasterStatus::Unconfirmed, $record->status);
        $this->assertSame($result->message, $record->last_error);
    }

    #[Test]
    public function a_proposal_db2_does_not_list_afterwards_is_unconfirmed_and_not_authorized(): void
    {
        $this->proposalShowsUp = false;
        $this->sourceRows = [$this->sourceRow(31)];
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Unconfirmed, $result->outcome);
        $this->assertStringContainsString('waiting for approval', $result->message);
        $this->assertCount(1, $this->targetWrites);
        $this->assertSame(SyncMasterStatus::Unconfirmed, $record->refresh()->status);
    }

    // ---- Send: update ---------------------------------------------------

    #[Test]
    public function update_puts_the_matched_price_with_db2_s_references(): void
    {
        $this->sourceRows = [$this->sourceRow(31, ['applicableBranch' => ['type' => 'SPECIFIC', 'branches' => [
            ['branchID' => 3, 'branchCode' => 'SNP', 'branchName' => 'Outlet Senopati', 'flagActive' => 1],
        ]]])];
        $this->targetRows = [$this->targetRow(77, ['price' => 14000])];
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame([[
            'method' => 'PUT',
            'path' => '/pricelist/77',
            'body' => [
                'supplierID' => 140,
                'currencyID' => 7,
                'productDetailID' => 5001,
                'price' => 14500.25,
                'priceDate' => '2026-11-01',
                'expireDate' => '2026-12-31',
                'branchIDs' => [30],
            ],
        ]], $this->targetWrites);
        $this->assertSame(77, $record->refresh()->target_id);

        $this->compare();
        $this->assertSame(SyncMasterComparison::Same, $this->record()->comparison);
    }

    #[Test]
    public function an_id_that_opens_another_price_in_db2_stops_the_update_before_writing(): void
    {
        $this->sourceRows = [$this->sourceRow(31)];
        $this->targetRows = [$this->targetRow(77, ['price' => 14000])];
        $this->detailOverrides[77] = ['productDetailID' => 9999, 'productCode' => 'ZZ-9'];
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Stopped, $result->outcome);
        $this->assertStringContainsString('Nothing was sent', $result->message);
        $this->assertSame([], $this->targetWrites);
        $this->assertSame(SyncMasterStatus::Compared, $record->refresh()->status);
    }
}
