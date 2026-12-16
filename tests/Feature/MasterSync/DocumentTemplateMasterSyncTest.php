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
use App\Sync\Masters\SyncMasterTypes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Fixtures\CoreDocumentTemplate;
use Tests\TestCase;

/**
 * Master sync of document templates from db1 (default) to db2 (ADR-036,
 * TODO-master-sync.md M4).
 *
 * The key is the template's name (the ERP refuses a second template with
 * the same name). Branches are matched by code, products by code and unit,
 * purposes by name, the supplier by code (by name when it has none,
 * ADR-038) and the currency by sign. The
 * request process and mode are fixed ids every company shares, so they are
 * copied. An update never takes a branch, product or cost center away from
 * db2's template.
 */
class DocumentTemplateMasterSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    /** @var array<string, array<string, mixed>> */
    private array $esb = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    private array $targetWrites = [];

    /** Whether db2 lists a created template afterwards. */
    private bool $createShowsUp = true;

    /** What db2 returns as the create's result. */
    private mixed $createResult = [];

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
                'templates' => [12 => $this->template(12)],
                'branches' => [
                    ['branchID' => 3, 'branchName' => 'Outlet Senopati', 'branchCode' => 'SNP'],
                    ['branchID' => 4, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG'],
                ],
                'purposes' => [['purposeID' => 7, 'purposeName' => 'Produksi', 'flagActive' => 1]],
                'suppliers' => [['supplierID' => 14, 'supplierCode' => 'PPJ', 'supplierName' => 'PT Properti Jaya']],
                'currencies' => [['currencyID' => 1, 'currencyName' => 'Rupiah', 'currencySign' => 'IDR']],
                'products' => [],
            ],
            self::TARGET_HOST => [
                'templates' => [],
                'branches' => [
                    ['branchID' => 31, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG'],
                    ['branchID' => 30, 'branchName' => 'Senopati (DB2)', 'branchCode' => 'snp '],
                    ['branchID' => 32, 'branchName' => 'Outlet Paskal', 'branchCode' => 'PSK'],
                ],
                'purposes' => [['purposeID' => 70, 'purposeName' => 'produksi', 'flagActive' => 1]],
                'suppliers' => [['supplierID' => 140, 'supplierCode' => 'ppj', 'supplierName' => 'Properti Jaya (DB2)']],
                'currencies' => [['currencyID' => 7, 'currencyName' => 'Rupiah Indonesia', 'currencySign' => 'idr']],
                'products' => [
                    ['productID' => 500, 'productCode' => 'rm-0001', 'productName' => 'Beras Premium', 'flagActive' => 1, 'units' => [
                        ['productDetailID' => 8001, 'uomName' => 'kg', 'flagActive' => 1],
                    ]],
                    ['productID' => 501, 'productCode' => 'RM-0002', 'productName' => 'Minyak Goreng', 'flagActive' => 1, 'units' => [
                        ['productDetailID' => 8002, 'uomName' => 'LTR', 'flagActive' => 1],
                        ['productDetailID' => 8003, 'uomName' => 'Jerigen', 'flagActive' => 1],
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
                    $this->esb[self::TARGET_HOST]['templates'][900] = $this->template(900, ['requestTemplateName' => $body['requestTemplateName']]);
                }

                return Http::response($this->ok($request->method() === 'POST' ? $this->createResult : null));
            }

            if ($path === '/document-template') {
                return Http::response($this->paged(array_values(array_map(static fn (array $template): array => [
                    'requestTemplateID' => $template['requestTemplateID'],
                    'requestTemplateName' => $template['requestTemplateName'],
                    'requestTemplateTypeNames' => 'Purchase Request',
                    'branchNames' => '',
                    'flagActive' => $template['flagActive'],
                ], $side['templates'])), $query));
            }

            if (preg_match('#^/document-template/(\d+)$#', $path, $match) === 1) {
                if ($host === self::TARGET_HOST && $this->targetDetailFails) {
                    return Http::response(['status' => 'fail', 'code' => 'EC03100099', 'message' => 'Internal error', 'result' => null, 'errors' => null], 500);
                }

                $template = $side['templates'][(int) $match[1]] ?? null;

                return $template === null
                    ? Http::response(['status' => 'fail', 'code' => 'EC03100004', 'message' => 'Not Found', 'result' => null, 'errors' => null], 400)
                    : Http::response($this->ok($template));
            }

            if ($path === '/purpose') {
                return Http::response($this->paged($side['purposes'], $query));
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

                return Http::response(['status' => 'fail', 'code' => 'EC03100004', 'message' => 'Not Found', 'result' => null, 'errors' => null], 400);
            }

            return Http::response($this->ok(match ($path) {
                '/branch' => $side['branches'],
                '/supplier/list' => $side['suppliers'],
                '/common/currency/active' => $side['currencies'],
                default => throw new RuntimeException('Unexpected read: '.$url),
            }));
        });
    }

    /**
     * "Weekly Kitchen Order" for Senopati and Kemang: rice (purpose
     * Produksi, purchase, mode +) and oil (no purpose, inactive line).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function template(int $id, array $overrides = []): array
    {
        return CoreDocumentTemplate::detail([
            'requestTemplateID' => $id,
            'branchIDs' => [3, 4],
            'costCenterIDs' => [],
            'supplierID' => 14,
            'currencyID' => 1,
            'destinationBranchID' => 4,
            'flagAutoTransfer' => 1,
            'allowZeroPricelist' => 0,
            'requestTemplateDetails' => [
                CoreDocumentTemplate::detailLine(['productID' => 900, 'requestProcessID' => 2, 'mode' => '+']),
                CoreDocumentTemplate::detailLine([
                    'ID' => 302,
                    'productID' => 901,
                    'productCode' => 'RM-0002',
                    'productDetailID' => 5002,
                    'productName' => 'Minyak Goreng',
                    'requestTemplateDetailName' => 'Minyak',
                    'purposeID' => null,
                    'requestProcessID' => 0,
                    'mode' => null,
                    'uomName' => 'LTR',
                    'flagActive' => 0,
                ]),
            ],
            ...$overrides,
        ]);
    }

    /**
     * The same template as db2 would hold it, with db2's ids.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function targetTemplate(int $id, array $overrides = []): array
    {
        $source = $this->template($id);

        return $this->template($id, [
            'branchIDs' => [30, 31],
            'supplierID' => 140,
            'currencyID' => 7,
            'destinationBranchID' => 31,
            'requestTemplateDetails' => [
                [...$source['requestTemplateDetails'][0], 'ID' => 401, 'productDetailID' => 8001, 'productCode' => 'rm-0001', 'uomName' => 'kg', 'purposeID' => 70],
                [...$source['requestTemplateDetails'][1], 'ID' => 402, 'productDetailID' => 8002],
            ],
            ...$overrides,
        ]);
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
        $run = app(StartMasterSyncRun::class)->start($step, SyncMasterType::DocumentTemplate, 'default', 'db2', [], null);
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

    private function record(string $key = 'name:weekly kitchen order'): SyncMasterRecord
    {
        return SyncMasterRecord::query()->where('master_type', SyncMasterType::DocumentTemplate)->where('source_key', $key)->firstOrFail();
    }

    private function compared(): SyncMasterRecord
    {
        $this->pull();
        $this->compare();

        return $this->record();
    }

    // ---- Registration -----------------------------------------------------

    #[Test]
    public function document_templates_are_a_master_type_the_screen_offers(): void
    {
        $this->assertSame('Document template', SyncMasterType::DocumentTemplate->label());
        $this->assertContains(
            ['value' => 'document-template', 'label' => 'Document template'],
            SyncMasterTypes::options(),
        );
    }

    // ---- Pull -------------------------------------------------------------

    #[Test]
    public function a_pull_keys_templates_by_name_and_reads_each_detail(): void
    {
        $this->esb[self::SOURCE_HOST]['templates'][13] = $this->template(13, ['requestTemplateName' => '  Daily   BAR order ']);

        $run = $this->pull();

        $this->assertSame(2, $run->counts['new']);
        $record = $this->record();
        $this->assertSame('Weekly Kitchen Order', $record->source_label);
        $this->assertSame([3, 4], $record->payload['branchIds']);
        $this->assertSame('RM-0001', $record->payload['lines'][0]['productCode']);
        $this->assertSame(2, $record->payload['lines'][0]['requestProcessId']);
        $this->assertSame(13, $this->record('name:daily bar order')->source_id);
    }

    #[Test]
    public function a_line_s_stock_or_cost_moving_at_the_source_is_no_change(): void
    {
        $this->pull();
        $source = $this->template(12);
        $source['requestTemplateDetails'][0]['stockQty'] = 99;
        $source['requestTemplateDetails'][0]['lastHpp'] = 1;
        $this->esb[self::SOURCE_HOST]['templates'][12] = $source;

        $run = $this->pull();

        $this->assertSame(1, $run->counts['unchanged'], json_encode($run->counts, JSON_THROW_ON_ERROR));
    }

    // ---- Compare ----------------------------------------------------------

    #[Test]
    public function a_new_template_s_draft_names_db2_s_branches_products_and_references(): void
    {
        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::New, $record->comparison, implode(' | ', $record->block_reasons ?? []));
        $this->assertSame('Weekly Kitchen Order', $record->draft['name']);
        $this->assertSame(1, $record->draft['typeId']);
        $this->assertSame([30, 31], $record->draft['branchIds']);
        $this->assertSame(140, $record->draft['supplierId']);
        $this->assertSame(7, $record->draft['currencyId']);
        $this->assertSame(31, $record->draft['destinationBranchId']);
        $this->assertTrue($record->draft['autoTransfer']);
        $this->assertFalse($record->draft['allowZeroPricelist']);
        $this->assertSame([
            [
                'productDetailId' => 8001,
                'productCode' => 'RM-0001',
                'uomName' => 'KG',
                'productName' => 'Beras Premium',
                'name' => 'Beras',
                'purposeId' => 70,
                'requestProcessId' => 2,
                'mode' => '+',
                'active' => true,
            ],
            [
                'productDetailId' => 8002,
                'productCode' => 'RM-0002',
                'uomName' => 'LTR',
                'productName' => 'Minyak Goreng',
                'name' => 'Minyak',
                'purposeId' => null,
                'requestProcessId' => 0,
                'mode' => null,
                'active' => false,
            ],
        ], $record->draft['lines']);
        $this->assertSame([SyncMasterAction::Create], $record->availableActions());
    }

    #[Test]
    public function a_supplier_without_a_code_is_matched_by_name(): void
    {
        // ADR-038, extended to document templates (owner, 2026-12-16).
        $this->esb[self::SOURCE_HOST]['suppliers'] = [['supplierID' => 14, 'supplierCode' => '', 'supplierName' => 'ARALUZ']];
        $this->esb[self::TARGET_HOST]['suppliers'] = [
            ['supplierID' => 140, 'supplierCode' => 'ppj', 'supplierName' => 'Properti Jaya (DB2)'],
            ['supplierID' => 141, 'supplierCode' => '', 'supplierName' => ' araluz '],
        ];

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::New, $record->comparison, implode(' | ', $record->block_reasons ?? []));
        $this->assertSame(141, $record->draft['supplierId']);
    }

    #[Test]
    public function a_supplier_without_a_code_needs_exactly_one_active_db2_supplier_with_its_name(): void
    {
        $this->esb[self::SOURCE_HOST]['suppliers'] = [['supplierID' => 14, 'supplierCode' => '', 'supplierName' => 'ARALUZ']];
        $this->esb[self::TARGET_HOST]['suppliers'] = [
            ['supplierID' => 141, 'supplierCode' => '', 'supplierName' => 'ARALUZ'],
            ['supplierID' => 142, 'supplierCode' => 'ARZ', 'supplierName' => 'Araluz'],
        ];

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertContains('Supplier "ARALUZ" has no code at default, and db2 has 2 active suppliers with this name.', $record->block_reasons);

        $this->esb[self::TARGET_HOST]['suppliers'] = [];
        $record = $this->compared();

        $this->assertContains('Supplier "ARALUZ" has no code at default, and db2 has no active supplier with this name. Sync the supplier first.', $record->block_reasons);
    }

    #[Test]
    public function every_reference_db2_lacks_is_a_block_reason(): void
    {
        $this->esb[self::TARGET_HOST]['branches'] = [['branchID' => 31, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG']];
        $this->esb[self::TARGET_HOST]['purposes'] = [];
        $this->esb[self::TARGET_HOST]['suppliers'] = [];
        $this->esb[self::TARGET_HOST]['products'] = [$this->esb[self::TARGET_HOST]['products'][1]];
        $source = $this->template(12, ['costCenterIDs' => [21]]);
        $source['requestTemplateDetails'][1]['uomName'] = 'Dus';
        $this->esb[self::SOURCE_HOST]['templates'][12] = $source;

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $reasons = implode("\n", $record->block_reasons ?? []);
        $this->assertStringContainsString('Branch "Outlet Senopati" (code SNP): db2 has no active branch with this code.', $reasons);
        $this->assertStringContainsString('Supplier "PT Properti Jaya" (code PPJ): db2 has no active supplier with this code.', $reasons);
        $this->assertStringContainsString('Cost centers: matching cost centers in db2 is not supported yet.', $reasons);
        $this->assertStringContainsString('Line 1, RM-0001 (KG): product RM-0001 is not in db2.', $reasons);
        $this->assertStringContainsString('Line 1, RM-0001 (KG): purpose "Produksi": db2 has no active purpose with this name.', $reasons);
        $this->assertStringContainsString('Line 2, RM-0002 (Dus): product RM-0002 has no unit "Dus" in db2 (it has: LTR, Jerigen).', $reasons);
    }

    #[Test]
    public function a_template_without_a_known_type_a_branch_or_a_line_is_blocked(): void
    {
        $this->esb[self::SOURCE_HOST]['templates'][12] = $this->template(12, [
            'requestTemplateTypeID' => 9,
            'branchIDs' => [],
            'requestTemplateDetails' => [],
        ]);

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame([
            'The template has no type the ERP knows (1 Purchase Request, 2 Usage Management, 3 Item Journal).',
            'The template has no branch; the ERP needs at least one.',
            'The template has no product; the ERP needs at least one.',
        ], $record->block_reasons);
    }

    #[Test]
    public function two_lines_that_become_the_same_db2_product_are_blocked(): void
    {
        $source = $this->template(12);
        $source['requestTemplateDetails'][1] = [...$source['requestTemplateDetails'][0], 'ID' => 303, 'productDetailID' => 5003, 'uomName' => 'Kg'];
        $this->esb[self::SOURCE_HOST]['templates'][12] = $source;

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame(['Line 2, RM-0001 (Kg): matches the same product in db2 as line 1.'], $record->block_reasons);
    }

    #[Test]
    public function a_matched_template_lists_what_an_update_would_change_but_not_what_only_db2_has(): void
    {
        $target = $this->targetTemplate(40, [
            'requestTemplateName' => 'weekly kitchen  order',
            'branchIDs' => [30, 31, 32],
            'costCenterIDs' => [55],
            'flagAutoTransfer' => 0,
        ]);
        $target['requestTemplateDetails'][0]['requestTemplateDetailName'] = 'Beras lama';
        $target['requestTemplateDetails'][] = [...$target['requestTemplateDetails'][1], 'ID' => 403, 'productDetailID' => 8003, 'uomName' => 'Jerigen'];
        $this->esb[self::TARGET_HOST]['templates'][40] = $target;

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Different, $record->comparison, implode(' | ', $record->block_reasons ?? []));
        $this->assertSame(40, $record->target_id);
        $this->assertSame(['name', 'autoTransfer', 'lines'], array_column($record->differences, 'field'));
        $this->assertSame([SyncMasterAction::Update, SyncMasterAction::Create], $record->availableActions());
    }

    #[Test]
    public function an_identical_template_is_the_same(): void
    {
        $this->esb[self::TARGET_HOST]['templates'][40] = $this->targetTemplate(40);

        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Same, $record->comparison, json_encode($record->differences, JSON_THROW_ON_ERROR));
    }

    // ---- Send -------------------------------------------------------------

    #[Test]
    public function create_posts_the_whole_template_and_finds_its_id(): void
    {
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame([[
            'method' => 'POST',
            'path' => '/document-template',
            'body' => [
                'requestTemplateName' => 'Weekly Kitchen Order',
                'requestTemplateTypeID' => 1,
                'flagActive' => 1,
                'branchIDs' => [30, 31],
                'requestTemplateDetails' => [
                    ['productDetailID' => 8001, 'requestTemplateDetailName' => 'Beras', 'purposeID' => 70, 'requestProcessID' => 2, 'mode' => '+', 'flagActive' => 1],
                    ['productDetailID' => 8002, 'requestTemplateDetailName' => 'Minyak', 'requestProcessID' => 0, 'flagActive' => 0],
                ],
                'flagAutoTransfer' => 1,
                'allowZeroPricelist' => 0,
                'supplierID' => 140,
                'currencyID' => 7,
                'destinationBranchID' => 31,
            ],
        ]], $this->targetWrites);

        $this->assertSame(900, $record->refresh()->target_id);
        $this->assertSame(SyncMasterStatus::Synced, $record->status);
    }

    #[Test]
    public function the_id_the_create_returns_is_used_when_there_is_one(): void
    {
        $this->createShowsUp = false;
        $this->createResult = ['requestTemplateID' => 77];
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame(77, $record->refresh()->target_id);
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
    public function a_template_inactive_at_the_source_is_created_inactive(): void
    {
        // Owner, 2026-12-16: an exception to "the sync does not create or
        // change inactive data", for document templates only.
        $this->esb[self::SOURCE_HOST]['templates'][12] = $this->template(12, ['flagActive' => 0]);
        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::New, $record->comparison, implode(' | ', $record->block_reasons ?? []));
        $this->assertFalse($record->draft['active']);

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame('POST', $this->targetWrites[0]['method']);
        $this->assertSame(0, $this->targetWrites[0]['body']['flagActive']);
    }

    #[Test]
    public function a_template_inactive_at_the_source_never_deactivates_db2_s(): void
    {
        $this->esb[self::SOURCE_HOST]['templates'][12] = $this->template(12, ['flagActive' => 0]);
        $this->esb[self::TARGET_HOST]['templates'][40] = $this->targetTemplate(40);
        $record = $this->compared();

        $this->assertSame(SyncMasterComparison::Same, $record->comparison, json_encode($record->differences, JSON_THROW_ON_ERROR).implode(' | ', $record->block_reasons ?? []));

        $target = $this->targetTemplate(40);
        $target['requestTemplateDetails'][0]['requestTemplateDetailName'] = 'Beras lama';
        $this->esb[self::TARGET_HOST]['templates'][40] = $target;
        $record = $this->compared();

        $this->assertSame(['lines'], array_column($record->differences, 'field'));

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame(1, $this->targetWrites[0]['body']['flagActive']);
    }

    #[Test]
    public function update_puts_the_source_s_template_keeping_what_only_db2_has(): void
    {
        $target = $this->targetTemplate(40, [
            'branchIDs' => [32, 30],
            'costCenterIDs' => [55],
            'supplierID' => null,
            'flagAutoTransfer' => 0,
        ]);
        $target['requestTemplateDetails'][0]['requestTemplateDetailName'] = 'Beras lama';
        $target['requestTemplateDetails'][] = [...$target['requestTemplateDetails'][1], 'ID' => 403, 'productDetailID' => 8003, 'uomName' => 'Jerigen', 'requestTemplateDetailName' => 'Minyak jerigen', 'flagActive' => 1];
        $this->esb[self::TARGET_HOST]['templates'][40] = $target;
        $record = $this->compared();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertSame([[
            'method' => 'PUT',
            'path' => '/document-template/40',
            'body' => [
                'requestTemplateName' => 'Weekly Kitchen Order',
                'requestTemplateTypeID' => 1,
                'flagActive' => 1,
                'branchIDs' => [30, 31, 32],
                'requestTemplateDetails' => [
                    ['productDetailID' => 8001, 'requestTemplateDetailName' => 'Beras', 'purposeID' => 70, 'requestProcessID' => 2, 'mode' => '+', 'flagActive' => 1],
                    ['productDetailID' => 8002, 'requestTemplateDetailName' => 'Minyak', 'requestProcessID' => 0, 'flagActive' => 0],
                    ['productDetailID' => 8003, 'requestTemplateDetailName' => 'Minyak jerigen', 'requestProcessID' => 0, 'flagActive' => 1],
                ],
                'flagAutoTransfer' => 1,
                'allowZeroPricelist' => 0,
                'supplierID' => 140,
                'currencyID' => 7,
                'destinationBranchID' => 31,
                'costCenterIDs' => [55],
                'requestTemplateID' => 40,
            ],
        ]], $this->targetWrites);
        $this->assertSame(SyncMasterStatus::Synced, $record->refresh()->status);
    }

    #[Test]
    public function an_update_whose_db2_template_cannot_be_read_sends_nothing(): void
    {
        $this->esb[self::TARGET_HOST]['templates'][40] = $this->targetTemplate(40, ['flagAutoTransfer' => 0]);
        $record = $this->compared();
        $this->targetDetailFails = true;
        Cache::flush();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertContains($result->outcome, [SyncMasterSendOutcome::Stopped, SyncMasterSendOutcome::Stale]);
        $this->assertSame([], $this->targetWrites);
        $this->assertNotSame(SyncMasterStatus::Unconfirmed, $record->refresh()->status);
    }
}
