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
use Tests\Fixtures\CoreDisbursement;
use Tests\TestCase;

/**
 * Disbursements, the third transaction the sync carries (B2,
 * TODO-sync-transaksi.md Phase 5.1).
 *
 * B1 "match by code": the branch (header and lines) by its code, the
 * currency by its sign, the supplier by its code; account numbers -- the
 * lines' and the cash / bank account -- must be active accounts on the
 * target. The bank details are plain text and go across as they are.
 * Attachments and the payments made against a disbursement are not synced.
 */
class DisbursementSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const NUMBER = CoreDisbursement::NUMBER;

    /**
     * @var array<string, array{branches: list<array<string, mixed>>, currencies: list<array<string, mixed>>, suppliers: list<array<string, mixed>>, accounts: array<string, array<string, mixed>>}>
     */
    private array $esb = [];

    /**
     * The source's disbursements: details by number.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $disbursements = [];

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
            'branches' => [
                ['branchID' => 3, 'branchName' => 'Outlet Senopati', 'branchCode' => 'SNP'],
                ['branchID' => 5, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG'],
            ],
            'currencies' => [['currencyID' => 1, 'currencyName' => 'Rupiah', 'currencySign' => 'IDR']],
            'suppliers' => [['supplierID' => 14, 'supplierCode' => 'PPJ', 'supplierName' => 'PT Properti Jaya']],
            'accounts' => [],
        ];

        $this->esb[self::TARGET_HOST] = [
            'branches' => [
                ['branchID' => 31, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG'],
                ['branchID' => 30, 'branchName' => 'Senopati (DB2)', 'branchCode' => 'snp '],
            ],
            'currencies' => [['currencyID' => 7, 'currencyName' => 'Rupiah Indonesia', 'currencySign' => 'idr']],
            'suppliers' => [
                ['supplierID' => 141, 'supplierCode' => 'OTHER', 'supplierName' => 'PT Properti Jaya'],
                ['supplierID' => 140, 'supplierCode' => 'ppj', 'supplierName' => 'Properti Jaya (DB2)'],
            ],
            'accounts' => [
                '6101' => CoreCoaAccount::row('6101', 'Beban Sewa', 4, 1),
                '1101' => CoreCoaAccount::row('1101', 'Kas', 4, 2),
            ],
        ];

        $this->disbursement();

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

                if ($request->method() === 'POST' && str_ends_with($path, '/finance/disbursement')) {
                    $this->created[] = $request->data();

                    return Http::response(CoreDisbursement::writeEnvelope(result: ['disbursementNum' => 'DB-DB2-0001']));
                }

                if ($request->method() === 'PATCH' && str_ends_with($path, '/authorize')) {
                    $this->authorized[] = basename(dirname($path));

                    return Http::response(CoreDisbursement::writeEnvelope());
                }

                throw new RuntimeException('Unexpected write: '.$request->method().' '.$url);
            }

            if (preg_match('#/accounting/coa/([^/]+)$#', $path, $match) === 1) {
                $account = $side['accounts'][rawurldecode($match[1])] ?? null;

                return $account === null
                    ? Http::response(CoreCoaAccount::notFoundResponse($path), 404)
                    : $this->ok($account);
            }

            if ($host === self::SOURCE_HOST && str_ends_with($path, '/finance/disbursement')) {
                $rows = [];

                foreach ($this->disbursements as $detail) {
                    if (isset($query['branchID']) && (int) $query['branchID'] !== $detail['branchID']) {
                        continue;
                    }

                    $rows[] = CoreDisbursement::row([
                        'disbursementNum' => $detail['disbursementNum'],
                        'branchID' => $detail['branchID'],
                        'statusID' => $detail['statusID'],
                        'statusName' => $detail['statusName'] ?? 'New',
                    ]);
                }

                return Http::response(CoreDisbursement::listResponse($rows, count($rows)));
            }

            if ($host === self::SOURCE_HOST && preg_match('#/finance/disbursement/([^/]+)$#', $path, $match) === 1) {
                $detail = $this->disbursements[rawurldecode($match[1])] ?? null;

                return $detail === null
                    ? Http::response(CoreDisbursement::notFoundResponse($path), 404)
                    : $this->ok($detail);
            }

            return $this->ok(match (true) {
                str_ends_with($path, '/branch') => $side['branches'],
                str_ends_with($path, '/common/currency/active') => $side['currencies'],
                str_ends_with($path, '/supplier/list') => $side['suppliers'],
                default => throw new RuntimeException('Unexpected path: '.$path),
            });
        });
    }

    private function ok(mixed $result): PromiseInterface
    {
        return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $result, 'errors' => null]);
    }

    /**
     * A credit disbursement without a cost center or project, unless the
     * overrides say otherwise.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function disbursement(array $overrides = [], string $number = self::NUMBER): void
    {
        $this->disbursements[$number] = CoreDisbursement::detailResult([
            'disbursementNum' => $number,
            'costCenterID' => 0,
            'costCenterName' => null,
            'projectID' => 0,
            'projectName' => null,
            ...$overrides,
        ]);
    }

    /**
     * A cash disbursement out of account 1101, to no supplier.
     */
    private function cashDisbursement(array $overrides = []): void
    {
        $this->disbursement([
            'paymentID' => 1,
            'paymentName' => 'Cash',
            'disbursementCoaNo' => '1101',
            'supplierID' => 0,
            'supplierName' => '',
            'creditTerm' => 0,
            'ref' => '',
            'invoiceDueDate' => '',
            'bankName' => '',
            'bankAccountName' => '',
            'bankAccountNumber' => '',
            ...$overrides,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function firstLine(array $overrides): void
    {
        $detail = $this->disbursements[self::NUMBER];
        $detail['disbursementDetails'][0] = [...$detail['disbursementDetails'][0], ...$overrides];
        $this->disbursements[self::NUMBER] = $detail;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function sync(SyncStep $step, array $filters = []): SyncRun
    {
        $run = SyncRun::query()->create([
            'step' => $step,
            'document_type' => SyncDocumentType::Disbursement,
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
    public function a_disbursement_is_pulled_for_the_period_with_its_branch_and_status(): void
    {
        $this->disbursement(['statusID' => 3, 'statusName' => 'Authorized']);

        $run = $this->pull();
        $document = SyncDocument::query()->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentType::Disbursement, $document->document_type);
        $this->assertSame('2026-03-25', $document->source_date?->toDateString());
        $this->assertSame(3, $document->source_branch_id);
        $this->assertSame('Authorized', $document->source_status_name);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/finance/disbursement?')
            && str_contains($request->url(), 'disbursementDateFrom=2026-03-01')
            && str_contains($request->url(), 'disbursementDateTo=2026-03-31'));
    }

    #[Test]
    public function a_pull_for_one_branch_asks_the_source_for_that_branch(): void
    {
        $this->disbursement(['branchID' => 5], 'DB202603250002');

        $this->pull([5]);

        $this->assertSame(['DB202603250002'], SyncDocument::query()->pluck('source_number')->all());
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/finance/disbursement?')
            && str_contains($request->url(), 'branchID=5'));
    }

    #[Test]
    public function a_pull_for_several_branches_keeps_only_theirs(): void
    {
        $this->disbursement(['branchID' => 5], 'DB202603250002');
        $this->disbursement(['branchID' => 9], 'DB202603250003');

        $this->pull([3, 5]);

        $this->assertEqualsCanonicalizing(
            [self::NUMBER, 'DB202603250002'],
            SyncDocument::query()->pluck('source_number')->all(),
        );
    }

    #[Test]
    public function payments_made_against_it_and_attachments_are_not_a_change(): void
    {
        $this->pull();
        $hash = SyncDocument::query()->sole()->payload_hash;

        $this->disbursement([
            'purchasePaymentDetails' => [],
            'imageAttachments' => [['ID' => 1, 'imageUrl' => 'https://cdn.example.test/a.jpg']],
            'statusID' => 3,
            'statusName' => 'Authorized',
        ]);
        $run = $this->pull();

        $this->assertSame(1, $run->counts['unchanged'] ?? null);
        $this->assertSame($hash, SyncDocument::query()->sole()->payload_hash);
    }

    #[Test]
    public function a_change_in_a_line_amount_is_a_change(): void
    {
        $this->pull();
        $hash = SyncDocument::query()->sole()->payload_hash;

        $this->firstLine(['amount' => 16000000]);
        $this->pull();

        $this->assertNotSame($hash, SyncDocument::query()->sole()->payload_hash);
    }

    // ------------------------------------------------------------ validate

    #[Test]
    public function a_credit_disbursement_whose_references_all_match_is_ready_with_a_draft_in_target_ids(): void
    {
        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            'date' => '2026-03-25',
            'branchId' => 30,
            'payment' => 2,
            'currencyId' => 7,
            'rate' => 1,
            'cashBankCoaNo' => null,
            'supplierId' => 140,
            'creditTerm' => 30,
            'reference' => 'INV-RUKO-03',
            'invoiceDueDate' => '2026-04-24',
            'notes' => 'Sewa ruko Maret [SYNC default: '.self::NUMBER.']',
            'lines' => [
                ['branchId' => 30, 'coaNo' => '6101', 'description' => 'Sewa Maret', 'amount' => 15000000.5],
            ],
            'bankName' => 'BCA',
            'bankAccountName' => 'PT Properti Jaya',
            'bankAccountNumber' => '1234567890123',
        ], $document->resolved_payload);
    }

    #[Test]
    public function a_cash_disbursement_is_ready_with_its_cash_bank_account_and_no_supplier(): void
    {
        $this->cashDisbursement();

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame(1, $document->resolved_payload['payment']);
        $this->assertSame('1101', $document->resolved_payload['cashBankCoaNo']);
        $this->assertNull($document->resolved_payload['supplierId']);
        $this->assertNull($document->resolved_payload['creditTerm']);
        $this->assertNull($document->resolved_payload['reference']);
    }

    #[Test]
    public function a_cash_bank_account_the_target_does_not_have_blocks_the_disbursement(): void
    {
        $this->cashDisbursement();
        unset($this->esb[self::TARGET_HOST]['accounts']['1101']);

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Blocked, $document->status);
        $this->assertSame(['Cash / bank account: account 1101 is not in db2.'], $document->block_reasons);
    }

    #[Test]
    public function a_cash_disbursement_without_a_cash_bank_account_is_blocked(): void
    {
        $this->cashDisbursement(['disbursementCoaNo' => '']);

        $document = $this->pullAndValidate();

        $this->assertSame(['A cash disbursement needs the cash / bank account it is paid from.'], $document->block_reasons);
    }

    #[Test]
    public function a_supplier_code_the_target_does_not_have_blocks_the_disbursement(): void
    {
        $this->esb[self::TARGET_HOST]['suppliers'] = [['supplierID' => 141, 'supplierCode' => 'OTHER', 'supplierName' => 'PT Properti Jaya']];

        $document = $this->pullAndValidate();

        $this->assertSame(['Supplier "PT Properti Jaya" (code PPJ): db2 has no active supplier with this code.'], $document->block_reasons);
    }

    #[Test]
    public function a_credit_disbursement_without_a_supplier_is_blocked(): void
    {
        $this->disbursement(['supplierID' => 0, 'supplierName' => '']);

        $document = $this->pullAndValidate();

        $this->assertSame(['A credit disbursement needs the supplier it is owed to.'], $document->block_reasons);
    }

    #[Test]
    public function a_cost_center_or_project_blocks_the_disbursement_until_they_can_be_matched(): void
    {
        $this->disbursement(['costCenterID' => 7, 'costCenterName' => 'Operasional', 'projectID' => 4, 'projectName' => 'Renovasi']);

        $document = $this->pullAndValidate();

        $this->assertSame([
            'Cost center "Operasional": matching cost centers in db2 is not supported yet.',
            'Project "Renovasi": matching projects in db2 is not supported yet.',
        ], $document->block_reasons);
    }

    #[Test]
    public function a_line_account_the_target_does_not_have_blocks_the_disbursement(): void
    {
        unset($this->esb[self::TARGET_HOST]['accounts']['6101']);

        $document = $this->pullAndValidate();

        $this->assertSame(['Line 1: account 6101 is not in db2.'], $document->block_reasons);
    }

    #[Test]
    public function a_line_without_a_description_and_a_zero_rate_are_blocked(): void
    {
        $this->disbursement(['rate' => 0]);
        $this->firstLine(['description' => '']);

        $document = $this->pullAndValidate();

        $this->assertSame([
            'The rate must be more than zero.',
            'Line 1: it has no description.',
        ], $document->block_reasons);
    }

    #[Test]
    public function a_currency_the_target_does_not_have_blocks_the_disbursement(): void
    {
        $this->esb[self::TARGET_HOST]['currencies'] = [];

        $document = $this->pullAndValidate();

        $this->assertSame(['Currency "Rupiah" (sign IDR): db2 has no active currency with this sign.'], $document->block_reasons);
    }

    // ---------------------------------------------------------------- push

    #[Test]
    public function a_ready_disbursement_is_created_on_the_target_with_target_ids_and_its_bank_details(): void
    {
        $this->pullAndValidate();

        $run = $this->sync(SyncStep::Push);
        $document = SyncDocument::query()->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentStatus::Synced, $document->status);
        $this->assertSame('DB-DB2-0001', $document->target_number);
        $this->assertSame([], $this->authorized);

        $this->assertCount(1, $this->created);
        $this->assertSame([
            'disbursementDate' => '2026-03-25',
            'branchID' => 30,
            'paymentID' => 2,
            'currencyID' => 7,
            'rate' => 1,
            'supplierID' => 140,
            'creditTerm' => 30,
            'ref' => 'INV-RUKO-03',
            'invoiceDueDate' => '2026-04-24',
            'additionalInformation' => 'Sewa ruko Maret [SYNC default: '.self::NUMBER.']',
            'disbursementDetails' => [
                ['branchID' => 30, 'coaNo' => '6101', 'description' => 'Sewa Maret', 'amount' => 15000000.5],
            ],
            'bankName' => 'BCA',
            'bankAccountName' => 'PT Properti Jaya',
            'bankAccountNumber' => '1234567890123',
        ], $this->created[0]);
    }

    #[Test]
    public function a_disbursement_authorized_at_the_source_is_authorized_on_the_target(): void
    {
        $this->disbursement(['statusID' => 3, 'statusName' => 'Authorized']);
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $this->assertSame(SyncDocumentStatus::Approved, SyncDocument::query()->sole()->status);
        $this->assertSame(['DB-DB2-0001'], $this->authorized);
    }
}
