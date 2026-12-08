<?php

namespace Tests\Feature\TransactionSync;

use App\Actions\TransactionSync\PullSyncDocuments;
use App\Actions\TransactionSync\PushSyncDocuments;
use App\Actions\TransactionSync\ValidateSyncDocuments;
use App\Authorization\Role;
use App\Models\EsbConnection;
use App\Models\SyncDocument;
use App\Models\SyncRun;
use App\Models\User;
use App\Sync\SyncDocumentStatus;
use App\Sync\SyncDocumentType;
use App\Sync\SyncRunStatus;
use App\Sync\SyncStep;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Fixtures\CoreAccounting;
use Tests\Fixtures\CoreCoaAccount;
use Tests\TestCase;

/**
 * Memorial journals, the second transaction the sync carries (B2,
 * TODO-sync-transaksi.md Phase 5.1).
 *
 * A journal has no branch of its own: each line has a branch, an account, a
 * currency and a rate. B1 "match by code": a line's branch is matched by its
 * code, its currency by its sign, and its account number must be an active
 * account on the target. The ERP judges whether the lines balance.
 */
class MemorialJournalSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const NUMBER = CoreAccounting::MJ;

    /**
     * What each side answers, by host. Tests change these.
     *
     * @var array<string, array{branches: list<array<string, mixed>>, currencies: list<array<string, mixed>>, accounts: array<string, array<string, mixed>>}>
     */
    private array $esb = [];

    /**
     * The source's journals: list rows and details by number.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $journals = [];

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
            'currencies' => [['currencyID' => 1, 'currencyName' => 'Rupiah', 'currencySign' => 'IDR']],
            'accounts' => [],
        ];

        $this->esb[self::TARGET_HOST] = [
            'branches' => [
                ['branchID' => 31, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG'],
                ['branchID' => 30, 'branchName' => 'Senopati (DB2)', 'branchCode' => 'snp '],
            ],
            'currencies' => [
                ['currencyID' => 9, 'currencyName' => 'US Dollar', 'currencySign' => 'USD'],
                ['currencyID' => 7, 'currencyName' => 'Rupiah Indonesia', 'currencySign' => 'idr'],
            ],
            'accounts' => [
                '6101' => CoreCoaAccount::row('6101', 'Beban Sewa', 4, 1),
                '2101' => CoreCoaAccount::row('2101', 'Hutang Usaha', 4, 2),
            ],
        ];

        $this->journals[self::NUMBER] = CoreAccounting::mjDetailResult();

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
            $side = $this->esb[$host];

            if ($request->method() !== 'GET') {
                if ($host !== self::TARGET_HOST) {
                    throw new RuntimeException('Nothing is written to the source: '.$request->method().' '.$url);
                }

                if ($request->method() === 'POST' && str_ends_with($path, '/accounting/memorial-journal')) {
                    $this->created[] = $request->data();

                    return Http::response(CoreAccounting::mjWrite(result: ['memorialJournalNum' => 'MJ-DB2-0001']));
                }

                if ($request->method() === 'PATCH' && str_ends_with($path, '/authorize')) {
                    $this->authorized[] = basename(dirname($path));

                    return Http::response(CoreAccounting::mjWrite());
                }

                throw new RuntimeException('Unexpected write: '.$request->method().' '.$url);
            }

            if (preg_match('#/accounting/coa/([^/]+)$#', $path, $match) === 1) {
                $account = $side['accounts'][rawurldecode($match[1])] ?? null;

                return $account === null
                    ? Http::response(CoreCoaAccount::notFoundResponse($path), 404)
                    : Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $account, 'errors' => null]);
            }

            if ($host === self::SOURCE_HOST && str_ends_with($path, '/accounting/memorial-journal')) {
                $rows = array_map(static fn (array $detail): array => CoreAccounting::mjRow([
                    'memorialJournalNum' => $detail['memorialJournalNum'],
                    'statusID' => $detail['statusID'],
                    'statusName' => $detail['statusName'],
                ]), array_values($this->journals));

                return Http::response(CoreAccounting::mjList($rows, count($rows)));
            }

            if ($host === self::SOURCE_HOST && preg_match('#/accounting/memorial-journal/([^/]+)$#', $path, $match) === 1) {
                $detail = $this->journals[rawurldecode($match[1])] ?? null;

                return $detail === null
                    ? Http::response(CoreAccounting::notFoundResponse($path), 404)
                    : Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $detail, 'errors' => null]);
            }

            $result = match (true) {
                str_ends_with($path, '/branch') => $side['branches'],
                str_ends_with($path, '/common/currency/active') => $side['currencies'],
                default => throw new RuntimeException('Unexpected path: '.$path),
            };

            return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $result, 'errors' => null]);
        });
    }

    /**
     * @param  array<string, mixed>  $overrides  merged into the source's detail
     */
    private function journal(array $overrides = []): void
    {
        $this->journals[self::NUMBER] = CoreAccounting::mjDetailResult($overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides  merged into the source's first line
     */
    private function firstLine(array $overrides): void
    {
        $detail = $this->journals[self::NUMBER];
        $detail['memorialJournalDetails'][0] = [...$detail['memorialJournalDetails'][0], ...$overrides];
        $this->journals[self::NUMBER] = $detail;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function sync(SyncStep $step, array $filters = []): SyncRun
    {
        $run = SyncRun::query()->create([
            'step' => $step,
            'document_type' => SyncDocumentType::MemorialJournal,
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
        return $this->sync(SyncStep::Pull, ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_ids' => []]);
    }

    private function pullAndValidate(): SyncDocument
    {
        $this->pull();
        $this->sync(SyncStep::Validate);

        return SyncDocument::query()->where('source_number', self::NUMBER)->sole();
    }

    // ---------------------------------------------------------------- pull

    #[Test]
    public function a_journal_is_pulled_for_the_period_with_its_status(): void
    {
        $this->journal(['statusID' => 3, 'statusName' => 'Authorized']);

        $run = $this->pull();
        $document = SyncDocument::query()->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentType::MemorialJournal, $document->document_type);
        $this->assertSame(self::NUMBER, $document->source_number);
        $this->assertSame('2026-03-26', $document->source_date?->toDateString());
        $this->assertSame(3, $document->source_status_id);
        $this->assertSame('Authorized', $document->source_status_name);
        $this->assertSame('6101', $document->payload['lines'][0]['coaNo']);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/accounting/memorial-journal?')
            && str_contains($request->url(), 'dateFrom=2026-03-01')
            && str_contains($request->url(), 'dateTo=2026-03-31'));
    }

    #[Test]
    public function a_change_in_names_or_attachments_alone_is_not_a_change(): void
    {
        $this->pull();
        $hash = SyncDocument::query()->sole()->payload_hash;

        $this->journal(['image' => [], 'statusID' => 3, 'statusName' => 'Authorized']);
        $this->firstLine(['description' => 'Sewa (renamed)', 'branchName' => 'Senopati baru']);
        $run = $this->pull();

        $this->assertSame(1, $run->counts['unchanged'] ?? null);
        $this->assertSame($hash, SyncDocument::query()->sole()->payload_hash);
    }

    #[Test]
    public function a_change_in_an_amount_is_a_change(): void
    {
        $this->pull();
        $hash = SyncDocument::query()->sole()->payload_hash;

        $this->firstLine(['drAmount' => 600000]);
        $this->pull();

        $this->assertNotSame($hash, SyncDocument::query()->sole()->payload_hash);
    }

    #[Test]
    public function a_pull_of_memorial_journals_cannot_be_narrowed_to_branches(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(Role::SuperAdmin->value);

        $this->actingAs($user)->post(route('transaction-sync.pull'), [
            'document_type' => SyncDocumentType::MemorialJournal->value,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'date_from' => '2026-03-01',
            'date_to' => '2026-03-31',
            'branch_ids' => [3],
        ])->assertSessionHasErrors('branch_ids');

        $this->assertSame(0, SyncRun::query()->count());
    }

    // ------------------------------------------------------------ validate

    #[Test]
    public function a_journal_whose_references_all_match_is_ready_with_a_draft_in_target_ids(): void
    {
        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Ready, $document->status, implode(' / ', $document->block_reasons ?? []));
        $this->assertSame([
            'date' => '2026-03-26',
            'notes' => 'Koreksi biaya sewa [SYNC default: '.self::NUMBER.']',
            'lines' => [
                ['id' => null, 'branchId' => 30, 'coaNo' => '6101', 'currencyId' => 7, 'rate' => 1, 'debit' => 500000, 'credit' => null, 'notes' => 'Koreksi'],
                ['id' => null, 'branchId' => 30, 'coaNo' => '2101', 'currencyId' => 7, 'rate' => 1, 'debit' => null, 'credit' => 500000, 'notes' => null],
            ],
        ], $document->resolved_payload);
    }

    #[Test]
    public function an_account_the_target_does_not_have_blocks_the_journal(): void
    {
        unset($this->esb[self::TARGET_HOST]['accounts']['2101']);

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Blocked, $document->status);
        $this->assertSame(['Line 2: account 2101 is not in db2.'], $document->block_reasons);
    }

    #[Test]
    public function an_account_inactive_on_the_target_blocks_the_journal(): void
    {
        $this->esb[self::TARGET_HOST]['accounts']['2101'] = CoreCoaAccount::row('2101', 'Hutang Usaha', 4, 2, ['flagActive' => 0]);

        $document = $this->pullAndValidate();

        $this->assertSame(['Line 2: account 2101 is not active in db2.'], $document->block_reasons);
    }

    #[Test]
    public function a_currency_the_target_does_not_have_blocks_the_journal(): void
    {
        $this->esb[self::TARGET_HOST]['currencies'] = [['currencyID' => 9, 'currencyName' => 'US Dollar', 'currencySign' => 'USD']];

        $document = $this->pullAndValidate();

        $this->assertSame(SyncDocumentStatus::Blocked, $document->status);
        $this->assertSame(['Currency "Rupiah" (sign IDR): db2 has no active currency with this sign.'], $document->block_reasons);
    }

    #[Test]
    public function a_branch_code_the_target_does_not_have_blocks_the_journal(): void
    {
        $this->esb[self::TARGET_HOST]['branches'] = [['branchID' => 31, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG']];

        $document = $this->pullAndValidate();

        $this->assertSame(['Branch "Outlet Senopati" (code SNP): db2 has no active branch with this code.'], $document->block_reasons);
    }

    #[Test]
    public function a_line_with_a_cost_center_or_project_is_blocked_until_they_can_be_matched(): void
    {
        $this->firstLine(['costCenterID' => 7, 'costCenterName' => 'Operasional', 'projectID' => 4, 'projectName' => 'Renovasi']);

        $document = $this->pullAndValidate();

        $this->assertSame([
            'Line 1: cost center "Operasional": matching cost centers in db2 is not supported yet.',
            'Line 1: project "Renovasi": matching projects in db2 is not supported yet.',
        ], $document->block_reasons);
    }

    #[Test]
    public function a_line_must_be_on_exactly_one_side_with_a_positive_rate(): void
    {
        $this->firstLine(['drAmount' => 0, 'crAmount' => 0, 'rate' => 0]);

        $document = $this->pullAndValidate();

        $this->assertSame([
            'Line 1: it has neither a debit nor a credit amount.',
            'Line 1: the rate must be more than zero.',
        ], $document->block_reasons);
    }

    #[Test]
    public function a_line_with_both_a_debit_and_a_credit_is_blocked(): void
    {
        $this->firstLine(['drAmount' => 100, 'crAmount' => 100]);

        $document = $this->pullAndValidate();

        $this->assertSame(['Line 1: it has both a debit and a credit amount.'], $document->block_reasons);
    }

    #[Test]
    public function a_journal_without_lines_or_a_date_is_blocked(): void
    {
        $this->journal(['memorialJournalDetails' => [], 'memorialJournalDate' => '']);

        $document = $this->pullAndValidate();

        $this->assertSame(['The document has no date.', 'The document has no lines.'], $document->block_reasons);
    }

    #[Test]
    public function notes_too_long_for_the_marker_block_the_journal(): void
    {
        $this->journal(['additionalInfo' => str_repeat('a', 990)]);

        $document = $this->pullAndValidate();

        $this->assertSame(['The notes are too long to add the sync marker (at most 1000 characters).'], $document->block_reasons);
    }

    #[Test]
    public function an_account_is_looked_up_once_per_validation(): void
    {
        $this->firstLine(['coaNo' => '2101']);

        $this->pullAndValidate();

        $lookups = Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/accounting/coa/2101'));

        $this->assertCount(1, $lookups);
    }

    // ---------------------------------------------------------------- push

    #[Test]
    public function a_ready_journal_is_created_on_the_target_with_target_ids(): void
    {
        $this->pullAndValidate();

        $run = $this->sync(SyncStep::Push);
        $document = SyncDocument::query()->sole();

        $this->assertSame(SyncRunStatus::Finished, $run->status, (string) $run->error);
        $this->assertSame(SyncDocumentStatus::Synced, $document->status);
        $this->assertSame('MJ-DB2-0001', $document->target_number);
        $this->assertSame([], $this->authorized);

        $this->assertCount(1, $this->created);
        $this->assertSame('2026-03-26', $this->created[0]['memorialJournalDate']);
        $this->assertSame('Koreksi biaya sewa [SYNC default: '.self::NUMBER.']', $this->created[0]['additionalInfo']);
        $this->assertSame([
            ['branchID' => 30, 'coaNo' => '6101', 'currencyID' => 7, 'rate' => 1, 'drAmount' => 500000, 'notes' => 'Koreksi'],
            ['branchID' => 30, 'coaNo' => '2101', 'currencyID' => 7, 'rate' => 1, 'crAmount' => 500000],
        ], $this->created[0]['memorialJournalDetails']);
    }

    #[Test]
    public function a_journal_authorized_at_the_source_is_authorized_on_the_target(): void
    {
        $this->journal(['statusID' => 3, 'statusName' => 'Authorized']);
        $this->pullAndValidate();

        $this->sync(SyncStep::Push);

        $this->assertSame(SyncDocumentStatus::Approved, SyncDocument::query()->sole()->status);
        $this->assertSame(['MJ-DB2-0001'], $this->authorized);
    }
}
