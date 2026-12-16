<?php

namespace Tests\Feature\TransactionSync;

use App\Actions\TransactionSync\ValidateSyncDocuments;
use App\Integrations\ESB\Mappers\PurchaseRequestMapper;
use App\Jobs\PullSyncDocuments as PullSyncDocumentsJob;
use App\Jobs\ValidateSyncDocuments as ValidateSyncDocumentsJob;
use App\Models\EsbConnection;
use App\Models\SyncDocument;
use App\Models\SyncDocumentEvent;
use App\Models\SyncReferenceMapping;
use App\Models\SyncRun;
use App\Models\User;
use App\Sync\SyncDocumentStatus;
use App\Sync\SyncDocumentType;
use App\Sync\SyncRunStatus;
use App\Sync\SyncStep;
use App\Sync\Types\PurchaseRequestSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Fixtures\CorePurchaseRequest;
use Tests\TestCase;

/**
 * Validating pulled transactions against the target connection
 * (TODO-sync-transaksi.md Phase 3).
 *
 * B1 was answered "match by code": no id from the source is trusted on the
 * target. A branch is matched by its code, a request template by its name on
 * the target branch, and a line by product code, unit and request process
 * name on the target template -- which is also where the target's
 * productDetailId and requestProcessId come from. A document with any
 * reference that does not match is blocked with every reason, never sent
 * with a guess. B3 was answered "every status": the source status is not
 * checked.
 *
 * A line with no template at all (owner, 2026-12-16) is matched by product
 * code and unit alone, and its request process id is copied: the vendor
 * fixes those ids (0-3) for every company.
 *
 * Validation only reads, from both connections.
 */
class ValidateSyncDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const NUMBER = 'PR202603260005';

    /**
     * What each side answers, by host. Tests change these.
     *
     * @var array<string, array{branches: list<array<string, mixed>>, templates: array<int, list<array<string, mixed>>>, lines: array<string, list<array<string, mixed>>>, allTemplates?: array<int, array<string, mixed>>, products?: list<array<string, mixed>>}>
     */
    private array $esb = [];

    private ?string $failOn = null;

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

        $this->esb[self::SOURCE_HOST] = [
            'branches' => [['branchID' => 3, 'branchName' => 'Outlet Senopati', 'branchCode' => 'SNP']],
            'templates' => [3 => [['requestTemplateID' => 7, 'requestTemplateName' => 'Weekly bar']]],
            'lines' => ['3:7' => [$this->templateLine(901, 1, 'Purchase', 'Air_mineral', 'Bottle')]],
        ];

        $this->esb[self::TARGET_HOST] = [
            'branches' => [
                ['branchID' => 31, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG'],
                ['branchID' => 30, 'branchName' => 'Senopati (DB2)', 'branchCode' => 'snp '],
            ],
            'templates' => [30 => [['requestTemplateID' => 70, 'requestTemplateName' => 'WEEKLY BAR']]],
            'lines' => ['30:70' => [$this->templateLine(9010, 11, 'Purchase', 'AIR_MINERAL', 'bottle')]],
            'products' => [
                ['productID' => 600, 'productCode' => 'AIR_MINERAL', 'productName' => 'Air mineral', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 9010, 'uomName' => 'bottle', 'flagActive' => 1],
                ]],
                ['productID' => 601, 'productCode' => 'es_batu', 'productName' => 'Es batu', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 9020, 'uomName' => 'BAG', 'flagActive' => 1],
                ]],
                ['productID' => 602, 'productCode' => 'EC0024', 'productName' => 'Tisu', 'flagActive' => 1, 'units' => [
                    ['productDetailID' => 9030, 'uomName' => 'PCS', 'flagActive' => 1],
                    ['productDetailID' => 9031, 'uomName' => 'PACK @ 10 PC', 'flagActive' => 1],
                    ['productDetailID' => 9032, 'uomName' => 'PACK @ 10 PCS', 'flagActive' => 0],
                    ['productDetailID' => 9033, 'uomName' => 'BOX', 'flagActive' => 0],
                ]],
            ],
        ];

        $this->fakeEsb();
    }

    /**
     * @return array<string, mixed>
     */
    private function templateLine(int $productDetailId, int $processId, string $processName, string $code, ?string $uom): array
    {
        return [
            'productCode' => $code,
            'productDetailID' => $productDetailId,
            'productID' => $productDetailId + 1000,
            'productName' => $code,
            'requestProcessID' => $processId,
            'requestProcessName' => $processName,
            'requestTemplateDetailName' => 'Drinks',
            'uomName' => $uom,
        ];
    }

    private function fakeEsb(): void
    {
        Http::fake(function (Request $request) {
            if ($request->method() !== 'GET') {
                throw new RuntimeException('Validation must only read: '.$request->method().' '.$request->url());
            }

            $url = $request->url();
            $host = str_starts_with($url, self::SOURCE_HOST) ? self::SOURCE_HOST
                : (str_starts_with($url, self::TARGET_HOST) ? self::TARGET_HOST : null);

            if ($host === null) {
                throw new RuntimeException('Unexpected host: '.$url);
            }

            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if ($this->failOn !== null && str_contains($url, $this->failOn)) {
                return Http::response(['code' => 'EC03100099', 'message' => 'Internal error', 'status' => 'fail', 'result' => null], 500);
            }

            $side = $this->esb[$host];

            if (str_ends_with($path, '/product/list')) {
                $code = strtoupper((string) ($query['productCode'] ?? ''));
                $rows = array_values(array_map(
                    static fn (array $product): array => array_diff_key($product, ['units' => true]),
                    array_filter($side['products'] ?? [], static fn (array $product): bool => str_contains(strtoupper($product['productCode']), $code)),
                ));

                return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => [
                    'count' => count($rows), 'data' => $rows, 'limit' => 50, 'next' => '', 'page' => 1, 'prev' => '',
                ], 'errors' => null]);
            }

            if (preg_match('#/product/(\d+)$#', $path, $match) === 1) {
                foreach ($side['products'] ?? [] as $product) {
                    if ($product['productID'] === (int) $match[1]) {
                        return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => [
                            ...array_diff_key($product, ['units' => true]), 'productDetails' => $product['units'],
                        ], 'errors' => null]);
                    }
                }
            }

            // Every template, active or not, by id: GET /document-template
            // filtered by name, and GET /document-template/{id}.
            if (str_ends_with($path, '/document-template')) {
                $name = strtoupper((string) ($query['requestTemplateName'] ?? ''));
                $rows = array_values(array_filter(
                    $side['allTemplates'] ?? [],
                    static fn (array $template): bool => str_contains(strtoupper($template['requestTemplateName']), $name)
                        && (! isset($query['flagActive']) || (int) $query['flagActive'] === $template['flagActive']),
                ));

                return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => [
                    'count' => count($rows), 'data' => $rows, 'limit' => 100, 'next' => '', 'page' => 1, 'prev' => '',
                ], 'errors' => null]);
            }

            if (preg_match('#/document-template/(\d+)$#', $path, $match) === 1) {
                $template = $side['allTemplates'][(int) $match[1]] ?? null;

                if ($template === null) {
                    return Http::response(['status' => 'fail', 'code' => 'EC03100004', 'message' => 'Not found', 'result' => null, 'errors' => null], 404);
                }

                return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $template, 'errors' => null]);
            }

            $result = match (true) {
                str_ends_with($path, '/branch') => $side['branches'],
                str_ends_with($path, '/document-template/list') => $side['templates'][(int) ($query['branchID'] ?? 0)] ?? [],
                str_ends_with($path, '/purchase-request/template-details') => $side['lines'][($query['branchID'] ?? '').':'.($query['requestTemplateID'] ?? '')] ?? [],
                // An empty source list, for the pull job tests.
                str_ends_with($path, CorePurchaseRequest::PATH) => CorePurchaseRequest::listResponse([], 0)['result'],
                default => throw new RuntimeException('Unexpected path: '.$path),
            };

            return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $result, 'errors' => null]);
        });
    }

    /**
     * A stored copy whose payload is what a pull of the vendor's detail
     * would store.
     *
     * @param  array<string, mixed>  $detail  merged into the vendor's detail result
     * @param  array<string, mixed>  $columns
     */
    private function stored(array $detail = [], array $columns = [], string $number = self::NUMBER): SyncDocument
    {
        $result = CorePurchaseRequest::detailResponse($number, $detail)['result'];

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode(app(PurchaseRequestMapper::class)->fromDetail($result)), true);

        return SyncDocument::query()->create(array_merge([
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'source_number' => $number,
            'source_date' => '2026-03-26',
            'source_branch_id' => 3,
            'source_branch_name' => 'Outlet Senopati',
            'payload' => $payload,
            'payload_hash' => hash('sha256', $number.json_encode($detail)),
            'status' => SyncDocumentStatus::Pulled,
            'pulled_at' => now(),
        ], $columns));
    }

    /**
     * @return array<string, mixed>
     */
    private function sourceLine(int $productDetailId, int $processId, string $code, ?string $uom = 'Bottle', float $qty = 24, int|string|null $templateId = null): array
    {
        return [
            // The vendor sends a line's template id as a string.
            'requestTemplateID' => $templateId ?? '0',
            'notes' => '',
            'productCode' => $code,
            'productDetailID' => $productDetailId,
            'productID' => 75,
            'productName' => $code,
            'qty' => $qty,
            'requestProcessID' => $processId,
            'uomName' => $uom,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function validate(array $filters = [], ?User $actor = null, string $target = 'db2'): SyncRun
    {
        $run = SyncRun::query()->create([
            'step' => SyncStep::Validate,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => $target,
            'filters' => $filters,
            'status' => SyncRunStatus::Running,
            'user_id' => $actor?->id,
            'started_at' => now(),
        ]);

        app(ValidateSyncDocuments::class)->handle($run);

        return $run->refresh();
    }

    // --------------------------------------------------------------- ready

    #[Test]
    public function a_document_whose_references_all_match_is_ready_with_a_draft_in_target_ids(): void
    {
        $document = $this->stored();

        $run = $this->validate();
        $document->refresh();

        $this->assertSame(SyncRunStatus::Finished, $run->status);
        $this->assertSame(['ready' => 1, 'blocked' => 0], $run->counts);
        $this->assertSame(SyncDocumentStatus::Ready, $document->status);
        $this->assertSame([], $document->block_reasons ?? []);
        $this->assertNotNull($document->validated_at);
        $this->assertSame($document->payload_hash, $document->validated_hash);

        $this->assertSame([
            'branchId' => 30,
            'date' => '2026-03-26',
            'requiredDate' => '2026-03-28',
            'lines' => [
                ['productDetailId' => 9010, 'requestProcessId' => 11, 'qty' => 24, 'notes' => null],
            ],
            'templateId' => 70,
            'notes' => 'Restock bar [SYNC default: '.self::NUMBER.']',
            'costCenterId' => null,
            'projectId' => null,
            'isTemplate' => false,
        ], $document->resolved_payload);
    }

    #[Test]
    public function a_document_without_notes_carries_only_the_source_marker(): void
    {
        $document = $this->stored(['additionalInfo' => '']);

        $this->validate();

        $this->assertSame('[SYNC default: '.self::NUMBER.']', $document->refresh()->resolved_payload['notes'] ?? null);
    }

    #[Test]
    public function the_source_status_is_not_checked(): void
    {
        $document = $this->stored(['statusID' => 1, 'statusName' => 'Draft']);

        $this->validate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->refresh()->status);
    }

    #[Test]
    public function the_same_product_under_two_processes_is_told_apart_by_the_process_name(): void
    {
        $this->esb[self::SOURCE_HOST]['lines']['3:7'] = [
            $this->templateLine(901, 2, 'Purchase', 'Air_mineral', 'Bottle'),
            $this->templateLine(901, 3, 'Transfer', 'Air_mineral', 'Bottle'),
        ];
        $this->esb[self::TARGET_HOST]['lines']['30:70'] = [
            $this->templateLine(9010, 12, 'Purchase', 'Air_mineral', 'Bottle'),
            $this->templateLine(9010, 13, 'Transfer', 'Air_mineral', 'Bottle'),
        ];
        $document = $this->stored(['purchaseRequestDetails' => [$this->sourceLine(901, 3, 'Air_mineral')]]);

        $this->validate();
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame(13, $document->resolved_payload['lines'][0]['requestProcessId'] ?? null);
    }

    // ------------------------------------------------------------- blocked

    #[Test]
    public function a_branch_code_the_target_does_not_have_blocks_the_document(): void
    {
        $this->esb[self::TARGET_HOST]['branches'] = [['branchID' => 31, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG']];
        $document = $this->stored();

        $run = $this->validate();
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Blocked, $document->status);
        $this->assertNull($document->resolved_payload);
        $this->assertSame(['ready' => 0, 'blocked' => 1], $run->counts);
        $this->assertSame(['Branch "Outlet Senopati" (code SNP): db2 has no active branch with this code.'], $document->block_reasons);
    }

    #[Test]
    public function a_source_branch_without_a_code_cannot_be_matched(): void
    {
        $this->esb[self::SOURCE_HOST]['branches'] = [['branchID' => 3, 'branchName' => 'Outlet Senopati', 'branchCode' => '']];
        $document = $this->stored();

        $this->validate();

        $this->assertSame(
            ['Branch "Outlet Senopati" has no code at default, so it cannot be matched in db2.'],
            $document->refresh()->block_reasons,
        );
    }

    #[Test]
    public function a_template_name_the_target_branch_does_not_have_blocks_the_document(): void
    {
        $this->esb[self::TARGET_HOST]['templates'][30] = [['requestTemplateID' => 71, 'requestTemplateName' => 'Weekly kitchen']];
        $document = $this->stored();

        $this->validate();

        $this->assertSame(
            ['Request template "Weekly bar": db2 has no active template with this name for branch SNP.'],
            $document->refresh()->block_reasons,
        );
    }

    /**
     * Template #7 no longer active at the source (owner, 2026-12-16): it is
     * read by its id and matched by name on the target, an inactive target
     * template on the branch included.
     */
    private function sourceTemplateInactive(): void
    {
        $this->esb[self::SOURCE_HOST]['templates'][3] = [];
        $this->esb[self::SOURCE_HOST]['allTemplates'][7] = ['requestTemplateID' => 7, 'requestTemplateName' => 'Weekly bar', 'flagActive' => 0, 'branchIDs' => [3]];
    }

    #[Test]
    public function a_template_inactive_at_the_source_is_matched_by_name_to_an_inactive_one_on_the_target_branch(): void
    {
        $this->sourceTemplateInactive();
        $this->esb[self::TARGET_HOST]['templates'][30] = [];
        $this->esb[self::TARGET_HOST]['allTemplates'] = [
            69 => ['requestTemplateID' => 69, 'requestTemplateName' => 'Weekly bar', 'flagActive' => 0, 'branchIDs' => [31]],
            70 => ['requestTemplateID' => 70, 'requestTemplateName' => 'WEEKLY BAR ', 'flagActive' => 0, 'branchIDs' => [30, 31]],
        ];
        $document = $this->stored();

        $this->validate();
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame(70, $document->resolved_payload['templateId'] ?? null);
        $this->assertSame(9010, $document->resolved_payload['lines'][0]['productDetailId'] ?? null);
    }

    #[Test]
    public function a_template_inactive_at_the_source_prefers_an_active_target_template_with_its_name(): void
    {
        $this->sourceTemplateInactive();
        $document = $this->stored();

        $this->validate();
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame(70, $document->resolved_payload['templateId'] ?? null);
    }

    #[Test]
    public function a_template_inactive_at_the_source_is_blocked_when_the_target_branch_has_none_with_its_name(): void
    {
        $this->sourceTemplateInactive();
        $this->esb[self::TARGET_HOST]['templates'][30] = [];
        $this->esb[self::TARGET_HOST]['allTemplates'] = [
            69 => ['requestTemplateID' => 69, 'requestTemplateName' => 'Weekly bar', 'flagActive' => 0, 'branchIDs' => [31]],
        ];
        $document = $this->stored();

        $this->validate();

        $this->assertSame(
            ['Request template "Weekly bar" (inactive at default): db2 has no template, active or inactive, with this name for branch SNP.'],
            $document->refresh()->block_reasons,
        );
    }

    #[Test]
    public function a_template_the_source_no_longer_has_at_all_is_blocked(): void
    {
        $this->esb[self::SOURCE_HOST]['templates'][3] = [];
        $document = $this->stored();

        $this->validate();

        $this->assertSame(
            ['Request template #7 is not found at default, so it cannot be matched in db2.'],
            $document->refresh()->block_reasons,
        );
    }

    #[Test]
    public function every_line_that_does_not_match_is_reported_not_only_the_first(): void
    {
        $this->esb[self::SOURCE_HOST]['lines']['3:7'][] = $this->templateLine(902, 1, 'Purchase', 'Es_batu', 'Bag');
        $this->esb[self::SOURCE_HOST]['lines']['3:7'][] = $this->templateLine(903, 1, 'Purchase', 'Lemon', 'Kg');
        $document = $this->stored(['purchaseRequestDetails' => [
            $this->sourceLine(901, 1, 'Air_mineral'),
            $this->sourceLine(902, 1, 'Es_batu', 'Bag'),
            $this->sourceLine(903, 1, 'Lemon', 'Kg'),
        ]]);

        $this->validate();
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Blocked, $document->status);
        $this->assertSame([
            'Line 2, Es_batu (Bag, Purchase): not on template "WEEKLY BAR" for branch SNP in db2.',
            'Line 3, Lemon (Kg, Purchase): not on template "WEEKLY BAR" for branch SNP in db2.',
        ], $document->block_reasons);
    }

    #[Test]
    public function a_product_in_another_unit_on_the_target_does_not_match(): void
    {
        $this->esb[self::TARGET_HOST]['lines']['30:70'] = [$this->templateLine(9010, 11, 'Purchase', 'Air_mineral', 'Box')];
        $document = $this->stored();

        $this->validate();

        $this->assertSame(
            ['Line 1, Air_mineral (Bottle, Purchase): not on template "WEEKLY BAR" for branch SNP in db2.'],
            $document->refresh()->block_reasons,
        );
    }

    #[Test]
    public function a_product_under_another_process_on_the_target_does_not_match(): void
    {
        $this->esb[self::TARGET_HOST]['lines']['30:70'] = [$this->templateLine(9010, 13, 'Transfer', 'Air_mineral', 'Bottle')];
        $document = $this->stored();

        $this->validate();

        $this->assertSame(SyncDocumentStatus::Blocked, $document->refresh()->status);
    }

    #[Test]
    public function a_line_whose_process_the_source_template_no_longer_shows_is_not_guessed(): void
    {
        $this->esb[self::SOURCE_HOST]['lines']['3:7'] = [];
        $document = $this->stored();

        $this->validate();

        $this->assertSame(
            ['Line 1, Air_mineral (Bottle): its request process is no longer on template "Weekly bar" at default, so it cannot be matched in db2.'],
            $document->refresh()->block_reasons,
        );
    }

    #[Test]
    public function a_document_without_any_template_is_matched_by_product_code_and_unit_with_its_process_copied(): void
    {
        $document = $this->stored(['requestTemplateID' => 0, 'purchaseRequestDetails' => [$this->sourceLine(901, 2, 'Air_mineral')]]);

        $this->validate();
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertIsArray($document->resolved_payload);
        $this->assertNull($document->resolved_payload['templateId']);
        $this->assertSame(
            [['productDetailId' => 9010, 'requestProcessId' => 2, 'qty' => 24, 'notes' => null]],
            $document->resolved_payload['lines'] ?? null,
        );
    }

    #[Test]
    public function a_line_without_a_template_whose_product_or_unit_db2_lacks_is_blocked(): void
    {
        $document = $this->stored(['requestTemplateID' => 0, 'purchaseRequestDetails' => [
            $this->sourceLine(901, 2, 'Air_mineral', 'Dus'),
            $this->sourceLine(905, 2, 'Lemon', 'Kg'),
        ]]);

        $this->validate();

        $this->assertSame([
            'Line 1, Air_mineral (Dus): product Air_mineral has no unit "Dus" in db2 (it has: bottle).',
            'Line 2, Lemon (Kg): product Lemon is not in db2.',
        ], $document->refresh()->block_reasons);
    }

    /**
     * Production, 2026-12-16: a unit inactive in both companies is still on
     * open requests and orders, so it is matched -- an active unit with the
     * same name first, else the inactive one.
     */
    #[Test]
    public function a_unit_inactive_in_db2_is_still_matched_by_its_name(): void
    {
        $document = $this->stored(['requestTemplateID' => 0, 'purchaseRequestDetails' => [
            $this->sourceLine(904, 2, 'EC0024', 'PACK @ 10 PCS'),
            $this->sourceLine(905, 2, 'EC0024', 'pcs'),
        ]]);

        $this->validate();
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([9032, 9030], array_column($document->resolved_payload['lines'] ?? [], 'productDetailId'));
    }

    #[Test]
    public function a_unit_db2_lacks_names_its_active_and_inactive_units(): void
    {
        $document = $this->stored(['requestTemplateID' => 0, 'purchaseRequestDetails' => [$this->sourceLine(904, 2, 'EC0024', 'PACK @ 12 PCS')]]);

        $this->validate();

        $this->assertSame(
            ['Line 1, EC0024 (PACK @ 12 PCS): product EC0024 has no unit "PACK @ 12 PCS" in db2 (it has: PCS, PACK @ 10 PC; inactive: PACK @ 10 PCS, BOX).'],
            $document->refresh()->block_reasons,
        );
    }

    #[Test]
    public function a_line_without_a_template_or_a_request_process_is_blocked(): void
    {
        $document = $this->stored(['requestTemplateID' => 0, 'purchaseRequestDetails' => [$this->sourceLine(901, 0, 'Air_mineral')]]);

        $this->validate();

        $this->assertSame(
            ['Line 1, Air_mineral (Bottle): it has neither a request template nor a request process, so it cannot be matched in db2.'],
            $document->refresh()->block_reasons,
        );
    }

    // ---------------------------------------- templates on the lines (staging)

    /**
     * On staging, a request with no header template (Central Kitchen) still
     * names a template on each line: the form picks lines from a branch's
     * templates. Each line is matched through its own template.
     */
    #[Test]
    public function a_document_without_a_header_template_is_matched_through_each_lines_template(): void
    {
        $document = $this->stored([
            'requestTemplateID' => 0,
            'purchaseRequestDetails' => [$this->sourceLine(901, 1, 'Air_mineral', templateId: '7')],
        ]);

        $this->validate();
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertIsArray($document->resolved_payload);
        $this->assertArrayHasKey('templateId', $document->resolved_payload);
        $this->assertNull($document->resolved_payload['templateId']);
        $this->assertSame(
            [['productDetailId' => 9010, 'requestProcessId' => 11, 'qty' => 24, 'notes' => null]],
            $document->resolved_payload['lines'] ?? null,
        );
    }

    #[Test]
    public function lines_from_two_templates_are_each_matched_through_their_own(): void
    {
        $this->esb[self::SOURCE_HOST]['templates'][3][] = ['requestTemplateID' => 8, 'requestTemplateName' => 'Kitchen'];
        $this->esb[self::SOURCE_HOST]['lines']['3:8'] = [$this->templateLine(902, 2, 'Transfer', 'Es_batu', 'Bag')];
        $this->esb[self::TARGET_HOST]['templates'][30][] = ['requestTemplateID' => 80, 'requestTemplateName' => 'kitchen'];
        $this->esb[self::TARGET_HOST]['lines']['30:80'] = [$this->templateLine(9020, 22, 'Transfer', 'ES_BATU', 'bag')];

        $document = $this->stored([
            'requestTemplateID' => 0,
            'purchaseRequestDetails' => [
                $this->sourceLine(901, 1, 'Air_mineral', templateId: '7'),
                $this->sourceLine(902, 2, 'Es_batu', 'Bag', 5, templateId: 8),
            ],
        ]);

        $this->validate();
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            ['productDetailId' => 9010, 'requestProcessId' => 11, 'qty' => 24, 'notes' => null],
            ['productDetailId' => 9020, 'requestProcessId' => 22, 'qty' => 5, 'notes' => null],
        ], $document->resolved_payload['lines'] ?? null);
    }

    #[Test]
    public function a_line_template_the_target_branch_does_not_have_blocks_with_its_name(): void
    {
        $this->esb[self::SOURCE_HOST]['templates'][3][] = ['requestTemplateID' => 8, 'requestTemplateName' => 'Kitchen'];
        $this->esb[self::SOURCE_HOST]['lines']['3:8'] = [$this->templateLine(902, 2, 'Transfer', 'Es_batu', 'Bag')];

        $document = $this->stored([
            'requestTemplateID' => 0,
            'purchaseRequestDetails' => [
                $this->sourceLine(901, 1, 'Air_mineral', templateId: 7),
                $this->sourceLine(902, 2, 'Es_batu', 'Bag', templateId: 8),
                $this->sourceLine(903, 2, 'Lemon', 'Kg', templateId: 8),
            ],
        ]);

        $this->validate();

        // One reason for the template, not one per line on it.
        $this->assertSame(
            ['Request template "Kitchen": db2 has no active template with this name for branch SNP.'],
            $document->refresh()->block_reasons,
        );
    }

    #[Test]
    public function a_line_without_a_template_beside_templated_lines_is_matched_by_code_and_unit(): void
    {
        $document = $this->stored([
            'requestTemplateID' => 0,
            'purchaseRequestDetails' => [
                $this->sourceLine(901, 1, 'Air_mineral', templateId: 7),
                $this->sourceLine(902, 3, 'Es_batu', 'Bag', 5),
            ],
        ]);

        $this->validate();
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            ['productDetailId' => 9010, 'requestProcessId' => 11, 'qty' => 24, 'notes' => null],
            ['productDetailId' => 9020, 'requestProcessId' => 3, 'qty' => 5, 'notes' => null],
        ], $document->resolved_payload['lines'] ?? null);
    }

    #[Test]
    public function two_lines_without_a_template_for_the_same_db2_product_and_process_are_blocked(): void
    {
        $document = $this->stored(['requestTemplateID' => 0, 'purchaseRequestDetails' => [
            $this->sourceLine(901, 2, 'Air_mineral'),
            $this->sourceLine(903, 2, 'AIR_MINERAL', 'bottle'),
        ]]);

        $this->validate();

        $this->assertSame(
            ['Line 2, AIR_MINERAL (bottle): matches the same product in db2 as line 1.'],
            $document->refresh()->block_reasons,
        );
    }

    #[Test]
    public function the_same_target_product_and_process_from_two_templates_is_one_line_only(): void
    {
        $this->esb[self::SOURCE_HOST]['templates'][3][] = ['requestTemplateID' => 8, 'requestTemplateName' => 'Kitchen'];
        $this->esb[self::SOURCE_HOST]['lines']['3:8'] = [$this->templateLine(901, 1, 'Purchase', 'Air_mineral', 'Bottle')];
        $this->esb[self::TARGET_HOST]['templates'][30][] = ['requestTemplateID' => 80, 'requestTemplateName' => 'Kitchen'];
        $this->esb[self::TARGET_HOST]['lines']['30:80'] = [$this->templateLine(9010, 11, 'Purchase', 'Air_mineral', 'Bottle')];

        $document = $this->stored([
            'requestTemplateID' => 0,
            'purchaseRequestDetails' => [
                $this->sourceLine(901, 1, 'Air_mineral', templateId: 7),
                $this->sourceLine(901, 1, 'Air_mineral', templateId: 8),
            ],
        ]);

        $this->validate();

        $this->assertSame(
            ['Line 2, Air_mineral (Bottle, Purchase): matches the same product in db2 as line 1.'],
            $document->refresh()->block_reasons,
        );
    }

    /**
     * A line's template is part of what is sent only where it differs from
     * the header's, so copies pulled before lines carried one keep their hash
     * (a sent copy does not turn changed_at_source), and a copy without a
     * header template is pulled again with its lines' templates.
     */
    #[Test]
    public function a_lines_template_counts_in_the_fingerprint_only_where_it_differs_from_the_headers(): void
    {
        $sync = app(PurchaseRequestSync::class);
        $mapper = app(PurchaseRequestMapper::class);
        $payload = function (array $detail) use ($mapper): array {
            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) json_encode($mapper->fromDetail(CorePurchaseRequest::detailResponse(self::NUMBER, $detail)['result'])), true);

            return $payload;
        };

        $sameAsHeader = $sync->fingerprint($payload([]));
        $this->assertArrayNotHasKey('requestTemplateId', $sameAsHeader['lines'][0]);

        $withoutHeader = $sync->fingerprint($payload(['requestTemplateID' => 0]));
        $this->assertSame(7, $withoutHeader['lines'][0]['requestTemplateId'] ?? null);
    }

    #[Test]
    public function a_cost_center_or_project_is_not_matched_yet_and_blocks(): void
    {
        $document = $this->stored(['costCenterID' => 5, 'costCenterName' => 'Bar', 'projectID' => 8, 'projectName' => 'Renovasi']);

        $this->validate();

        $this->assertSame([
            'Cost center "Bar": matching cost centers in db2 is not supported yet.',
            'Project "Renovasi": matching projects in db2 is not supported yet.',
        ], $document->refresh()->block_reasons);
    }

    #[Test]
    public function a_line_without_a_positive_quantity_is_blocked(): void
    {
        $document = $this->stored(['purchaseRequestDetails' => [$this->sourceLine(901, 1, 'Air_mineral', 'Bottle', 0)]]);

        $this->validate();

        $this->assertContains('Line 1, Air_mineral: the quantity must be more than zero.', $document->refresh()->block_reasons ?? []);
    }

    #[Test]
    public function notes_too_long_with_the_marker_are_blocked(): void
    {
        $document = $this->stored(['additionalInfo' => str_repeat('x', 990)]);

        $this->validate();

        $this->assertSame(
            ['The notes are too long to add the sync marker (at most 1000 characters).'],
            $document->refresh()->block_reasons,
        );
    }

    // ----------------------------------------------------------- lifecycle

    #[Test]
    public function a_ready_document_becomes_blocked_when_the_target_changes_and_back(): void
    {
        $document = $this->stored();
        $this->validate();
        $this->assertSame(SyncDocumentStatus::Ready, $document->refresh()->status);

        $saved = $this->esb[self::TARGET_HOST]['lines']['30:70'];
        $this->esb[self::TARGET_HOST]['lines']['30:70'] = [];
        $this->validate();
        $document->refresh();
        $this->assertSame(SyncDocumentStatus::Blocked, $document->status);
        $this->assertNull($document->resolved_payload);

        $this->esb[self::TARGET_HOST]['lines']['30:70'] = $saved;
        $this->validate();
        $this->assertSame(SyncDocumentStatus::Ready, $document->refresh()->status);
    }

    #[Test]
    public function a_failed_document_is_validated_again(): void
    {
        $document = $this->stored(columns: ['status' => SyncDocumentStatus::Failed, 'last_error' => 'Rejected']);

        $this->validate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->refresh()->status);
    }

    #[Test]
    public function documents_sent_or_being_sent_are_not_touched(): void
    {
        $documents = [];

        foreach ([SyncDocumentStatus::Sending, SyncDocumentStatus::Synced, SyncDocumentStatus::Unconfirmed, SyncDocumentStatus::Approved, SyncDocumentStatus::ChangedAtSource] as $i => $status) {
            $documents[] = $this->stored(columns: ['status' => $status], number: 'PR20260326000'.$i);
        }

        $run = $this->validate();

        foreach ($documents as $document) {
            $before = $document->status;
            $document->refresh();
            $this->assertSame($before, $document->status);
            $this->assertNull($document->validated_at);
        }

        $this->assertSame(['ready' => 0, 'blocked' => 0], $run->counts);
        $this->assertSame(0, SyncDocumentEvent::query()->count());
    }

    #[Test]
    public function only_the_runs_type_and_connection_pair_is_validated(): void
    {
        EsbConnection::query()->create([
            'connection' => 'db3',
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => 'https://esb.example.test/db3-core',
            'auth_mechanism' => 'static_token',
            'credentials' => ['static_token' => 'token-db3'],
            'is_active' => true,
        ]);
        $other = $this->stored(columns: ['target_connection' => 'db3']);
        $mine = $this->stored(number: 'PR202603260006');

        $this->validate();

        $this->assertSame(SyncDocumentStatus::Ready, $mine->refresh()->status);
        $this->assertSame(SyncDocumentStatus::Pulled, $other->refresh()->status);
    }

    #[Test]
    public function a_change_of_status_is_recorded_as_an_event_and_an_unchanged_result_is_not(): void
    {
        $actor = User::factory()->create();
        $document = $this->stored();

        $run = $this->validate(actor: $actor);
        $this->validate(actor: $actor);

        $events = SyncDocumentEvent::query()->where('sync_document_id', $document->id)->get();
        $this->assertCount(1, $events);
        $this->assertSame('validated', $events[0]->event);
        $this->assertSame('pulled', $events[0]->from_status);
        $this->assertSame('ready', $events[0]->to_status);
        $this->assertSame($actor->id, $events[0]->user_id);
        $this->assertSame($run->id, $events[0]->sync_run_id);
    }

    #[Test]
    public function a_new_block_reason_is_recorded_even_if_the_document_stays_blocked(): void
    {
        $this->esb[self::TARGET_HOST]['lines']['30:70'] = [];
        $document = $this->stored();
        $this->validate();

        $this->esb[self::TARGET_HOST]['branches'] = [];
        $this->validate(['refresh_mapping' => true]);

        $events = SyncDocumentEvent::query()->where('sync_document_id', $document->id)->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame(['reasons' => $document->refresh()->block_reasons], $events[1]->context);
    }

    // ------------------------------------------------------------ mappings

    #[Test]
    public function matched_branches_and_templates_are_remembered_for_the_pair(): void
    {
        $this->stored();

        $this->validate();

        $this->assertSame(2, SyncReferenceMapping::query()->count());
        $branch = SyncReferenceMapping::query()->where('reference_type', 'branch')->sole();
        $this->assertSame(['default', 'db2', '3', 30, 'SNP'], [
            $branch->source_connection, $branch->target_connection, $branch->source_key, $branch->target_id, $branch->matched_on,
        ]);

        // The next validation reads neither branch nor template lists.
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/branch') || str_contains($request->url(), '/document-template/list')) {
                throw new RuntimeException('Remembered references must not be looked up again: '.$request->url());
            }

            return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'errors' => null, 'result' => str_starts_with($request->url(), self::SOURCE_HOST)
                ? $this->esb[self::SOURCE_HOST]['lines']['3:7']
                : $this->esb[self::TARGET_HOST]['lines']['30:70']]);
        });

        $document = $this->stored(number: 'PR202603260007');
        $this->validate();
        $this->assertSame(SyncDocumentStatus::Ready, $document->refresh()->status);
    }

    #[Test]
    public function reloading_the_mapping_looks_every_reference_up_again(): void
    {
        $document = $this->stored();
        $this->validate();
        $this->assertSame(30, $document->refresh()->resolved_payload['branchId'] ?? null);

        // The target re-coded its branches since.
        $this->esb[self::TARGET_HOST]['branches'] = [['branchID' => 32, 'branchName' => 'Senopati baru', 'branchCode' => 'SNP']];
        $this->esb[self::TARGET_HOST]['templates'][32] = $this->esb[self::TARGET_HOST]['templates'][30];
        $this->esb[self::TARGET_HOST]['lines']['32:70'] = $this->esb[self::TARGET_HOST]['lines']['30:70'];

        $this->validate();
        $this->assertSame(30, $document->refresh()->resolved_payload['branchId'] ?? null);

        $this->validate(['refresh_mapping' => true]);
        $this->assertSame(32, $document->refresh()->resolved_payload['branchId'] ?? null);
    }

    #[Test]
    public function a_failed_match_is_not_remembered(): void
    {
        $this->esb[self::TARGET_HOST]['branches'] = [];
        $this->stored();

        $this->validate();

        $this->assertSame(0, SyncReferenceMapping::query()->count());
    }

    // ------------------------------------------------------------ failures

    #[Test]
    public function an_esb_failure_stops_the_run_and_leaves_documents_as_they_were(): void
    {
        $document = $this->stored();
        $this->failOn = 'template-details';

        $run = $this->validate();

        $this->assertSame(SyncRunStatus::Stopped, $run->status);
        $this->assertStringStartsWith('Validation stopped:', (string) $run->stopped_reason);
        $this->assertSame(SyncDocumentStatus::Pulled, $document->refresh()->status);
    }

    #[Test]
    public function validation_only_reads_and_reads_the_target_with_its_own_token(): void
    {
        $this->stored();

        $this->validate();

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::TARGET_HOST)
            && str_contains(implode(' ', $request->header('Authorization')), 'token-db2'));
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), self::TARGET_HOST)
            && str_contains(implode(' ', $request->header('Authorization')), 'token-db1'));
    }

    // ---------------------------------------------------------------- jobs

    #[Test]
    public function a_finished_pull_queues_a_validation_for_the_same_pair(): void
    {
        Queue::fake([ValidateSyncDocumentsJob::class]);

        $actor = User::factory()->create();
        $pull = SyncRun::query()->create([
            'step' => SyncStep::Pull,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'filters' => ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_ids' => []],
            'status' => SyncRunStatus::Running,
            'user_id' => $actor->id,
            'started_at' => now(),
        ]);

        PullSyncDocumentsJob::dispatchSync($pull->id);

        $this->assertSame(SyncRunStatus::Finished, $pull->refresh()->status, (string) $pull->stopped_reason);
        $validation = SyncRun::query()->where('step', SyncStep::Validate)->sole();
        $this->assertSame(SyncRunStatus::Running, $validation->status);
        $this->assertSame(['default', 'db2', $actor->id], [$validation->source_connection, $validation->target_connection, $validation->user_id]);
        Queue::assertPushed(ValidateSyncDocumentsJob::class, fn (ValidateSyncDocumentsJob $job): bool => $job->runId === $validation->id);
    }

    #[Test]
    public function a_stopped_pull_queues_nothing(): void
    {
        Queue::fake([ValidateSyncDocumentsJob::class]);
        $this->failOn = CorePurchaseRequest::PATH;

        $pull = SyncRun::query()->create([
            'step' => SyncStep::Pull,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'filters' => ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_ids' => []],
            'status' => SyncRunStatus::Running,
            'started_at' => now(),
        ]);

        PullSyncDocumentsJob::dispatchSync($pull->id);

        $this->assertSame(SyncRunStatus::Stopped, $pull->refresh()->status);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function a_validation_job_that_dies_marks_its_run_stopped(): void
    {
        $run = SyncRun::query()->create([
            'step' => SyncStep::Validate,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'filters' => [],
            'status' => SyncRunStatus::Running,
            'started_at' => now(),
        ]);

        (new ValidateSyncDocumentsJob($run->id))->failed(new RuntimeException('boom'));

        $this->assertSame(SyncRunStatus::Stopped, $run->refresh()->status);
    }
}
