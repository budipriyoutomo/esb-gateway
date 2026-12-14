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
use Tests\Fixtures\CoreCustomer;
use Tests\TestCase;

/**
 * Master sync of customers from db1 (default) to db2 (ADR-036,
 * TODO-master-sync.md Phase M4).
 *
 * A customer is keyed by its code (by its name when it has none). The
 * source's detail is read for every customer. The target's category is
 * matched by name, its sales representative by code; the receivable account
 * must be an active account there. A contact's greeting is copied as it is.
 * An update keeps every contact, branch and bank account db2 has, with its
 * own id: the sync never deletes in db2.
 */
class CustomerMasterSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    /**
     * Per host: customers (detail rows by id), categories, sales reps, accounts.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $esb = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    private array $targetWrites = [];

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
            'customers' => [CoreCustomer::ID => CoreCustomer::detail()],
            'categories' => [['customerCategoryID' => 2, 'customerCategoryName' => 'Corporate', 'flagActive' => 1]],
            'salesReps' => [['salesRepID' => 8, 'salesRepCode' => 'S-08', 'salesRepName' => 'Andi', 'flagActive' => 1]],
            'accounts' => ['1103.001'],
        ];
        $this->esb[self::TARGET_HOST] = [
            'customers' => [],
            'categories' => [['customerCategoryID' => 20, 'customerCategoryName' => 'corporate', 'flagActive' => 1]],
            'salesReps' => [['salesRepID' => 80, 'salesRepCode' => 's-08', 'salesRepName' => 'Andi', 'flagActive' => 1]],
            'accounts' => ['1103.001'],
        ];

        $this->fakeEsb();
    }

    private function fakeEsb(): void
    {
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

                $this->targetWrites[] = ['method' => $request->method(), 'path' => $path, 'body' => $request->data()];

                return Http::response($this->ok($request->method() === 'POST' ? ['customerID' => 900] : null));
            }

            if ($path === '/customer') {
                $rows = array_values(array_map(
                    static fn (array $customer): array => CoreCustomer::row([
                        'customerID' => $customer['customerID'],
                        'customerCode' => $customer['customerCode'],
                        'customerName' => $customer['customerName'],
                        'flagActive' => $customer['flagActive'],
                    ]),
                    $side['customers'],
                ));
                $page = (int) ($query['page'] ?? 1);
                $limit = (int) ($query['limit'] ?? 20);

                return Http::response($this->ok([
                    'count' => count($rows), 'data' => array_slice($rows, ($page - 1) * $limit, $limit),
                    'limit' => $limit, 'next' => '', 'page' => $page, 'prev' => '',
                ]));
            }

            if (preg_match('#^/customer/(\d+)$#', $path, $match) === 1) {
                $customer = $side['customers'][(int) $match[1]] ?? null;

                return $customer === null
                    ? Http::response(['status' => 'fail', 'code' => 'EC03100004', 'message' => 'Not Found', 'result' => null, 'errors' => null], 400)
                    : Http::response($this->ok($customer));
            }

            if (preg_match('#^/accounting/coa/(.+)$#', $path, $match) === 1) {
                $coaNo = rawurldecode($match[1]);

                return in_array($coaNo, $side['accounts'], true)
                    ? Http::response($this->ok(['coaNo' => $coaNo, 'description' => 'Piutang', 'coaLevel' => 4, 'flagActive' => 1]))
                    : Http::response(['status' => 'fail', 'code' => 'EC03100004', 'message' => 'Not Found', 'result' => null, 'errors' => null], 400);
            }

            return Http::response($this->ok(match ($path) {
                '/customer/category' => $side['categories'],
                '/sales-representative/list' => $side['salesReps'],
                default => throw new RuntimeException('Unexpected read: '.$url),
            }));
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function ok(mixed $result): array
    {
        return ['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $result, 'errors' => null];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function givenTarget(int $id, array $overrides = []): void
    {
        $this->esb[self::TARGET_HOST]['customers'][$id] = CoreCustomer::detail(['customerID' => $id, 'customerCategoryID' => 20, 'salesRepID' => 80, ...$overrides]);
    }

    private function startRun(SyncMasterStep $step): SyncMasterRun
    {
        $run = app(StartMasterSyncRun::class)->start($step, SyncMasterType::Customer, 'default', 'db2', [], null);
        $this->assertNotNull($run);

        return $run;
    }

    private function pullAndCompare(): SyncMasterRecord
    {
        $pull = $this->startRun(SyncMasterStep::Pull);
        app(PullSyncMasters::class)->handle($pull);
        $compare = $this->startRun(SyncMasterStep::Compare);
        app(CompareSyncMasters::class)->handle($compare);

        return $this->record();
    }

    private function record(string $key = 'code:C-041'): SyncMasterRecord
    {
        return SyncMasterRecord::query()->where('master_type', SyncMasterType::Customer)->where('source_key', $key)->firstOrFail();
    }

    #[Test]
    public function a_pull_keys_customers_by_code_or_else_by_name_and_reads_each_detail(): void
    {
        $this->esb[self::SOURCE_HOST]['customers'][42] = CoreCustomer::detail(['customerID' => 42, 'customerCode' => null, 'customerName' => 'Ibu  Sari']);

        $run = $this->startRun(SyncMasterStep::Pull);
        app(PullSyncMasters::class)->handle($run);

        $this->assertSame(2, $run->refresh()->counts['new']);
        $record = $this->record();
        $this->assertSame('PT Sentosa Abadi (C-041)', $record->source_label);
        $this->assertSame('Rina', $record->payload['pics'][0]['name']);
        $this->assertSame(42, $this->record('name:ibu sari')->source_id);
    }

    #[Test]
    public function a_new_customer_s_draft_names_db2_s_category_and_sales_rep_and_copies_the_greeting(): void
    {
        $record = $this->pullAndCompare();

        $this->assertSame(SyncMasterComparison::New, $record->comparison);
        $this->assertSame(20, $record->draft['categoryId']);
        $this->assertSame(80, $record->draft['salesRepId']);
        $this->assertSame('1103.001', $record->draft['receivableCoaNo']);
        $this->assertSame(2, $record->draft['paymentId']);
        $this->assertSame(2, $record->draft['pics'][0]['greetingId']);
        $this->assertNull($record->draft['pics'][0]['id']);
        $this->assertNull($record->draft['branches'][0]['id']);
    }

    #[Test]
    public function every_reference_db2_lacks_is_a_block_reason(): void
    {
        $this->esb[self::TARGET_HOST]['categories'] = [];
        $this->esb[self::TARGET_HOST]['salesReps'] = [];
        $this->esb[self::TARGET_HOST]['accounts'] = [];

        $record = $this->pullAndCompare();

        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame([
            'Customer category "Corporate": db2 has no active customer category with this name.',
            'Sales representative "Andi" (code S-08): db2 has no active sales representative with this code.',
            'Receivable account: account 1103.001 is not in db2.',
        ], $record->block_reasons);
    }

    #[Test]
    public function a_contact_email_is_trimmed_and_one_the_erp_would_refuse_blocks_the_customer(): void
    {
        $pic = CoreCustomer::detail()['customerPic'][0];
        $this->esb[self::SOURCE_HOST]['customers'][CoreCustomer::ID] = CoreCustomer::detail(['customerPic' => [
            [...$pic, 'email' => ' rina@example.test '],
            [...$pic, 'picCustomerID' => 12, 'picName' => 'Budi', 'email' => 'budi@', 'flagDefault' => 0],
            [...$pic, 'picCustomerID' => 13, 'picName' => 'Sari', 'email' => 'a@b.com; c@d.com', 'flagDefault' => 0],
        ]]);

        $record = $this->pullAndCompare();

        $this->assertSame('rina@example.test', $record->payload['pics'][0]['email']);
        $this->assertSame(SyncMasterComparison::Blocked, $record->comparison);
        $this->assertSame([
            'Contact "Budi": email "budi@" is not an address the ERP accepts. Correct it in default, then pull again.',
            'Contact "Sari": email "a@b.com; c@d.com" is not an address the ERP accepts. Correct it in default, then pull again.',
        ], $record->block_reasons);
    }

    #[Test]
    public function the_erp_s_own_no_email_placeholder_does_not_block_and_is_kept_as_read(): void
    {
        $pic = CoreCustomer::detail()['customerPic'][0];
        $this->esb[self::SOURCE_HOST]['customers'][CoreCustomer::ID] = CoreCustomer::detail(['customerPic' => [
            [...$pic, 'picName' => 'Admin', 'email' => '_@_._'],
        ]]);

        $record = $this->pullAndCompare();

        $this->assertNotSame(SyncMasterComparison::Blocked, $record->comparison, implode(' | ', $record->block_reasons ?? []));
        $this->assertSame('_@_._', $record->payload['pics'][0]['email']);
    }

    #[Test]
    public function an_update_is_sent_when_a_contact_only_db2_has_carries_the_erp_s_no_email_placeholder(): void
    {
        $this->givenTarget(410, [
            'phone1' => '021999999',
            'customerPic' => [
                ['picCustomerID' => 502, 'greetingID' => 1, 'picName' => 'Joko', 'cellPhone' => null, 'email' => '_@_._', 'flagDefault' => 1, 'flagSendingSOEmail' => 0, 'flagActive' => 1],
            ],
        ]);
        $record = $this->pullAndCompare();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        // The ERP refuses "_@_._" on a write ("failed to validate email"); it is sent as no email.
        $joko = array_values(array_filter($this->targetWrites[0]['body']['customerPic'], static fn (array $pic): bool => $pic['picName'] === 'Joko'))[0];
        $this->assertArrayNotHasKey('email', $joko);
    }

    #[Test]
    public function an_update_is_not_sent_when_a_contact_only_db2_has_carries_an_email_the_erp_would_refuse(): void
    {
        $this->givenTarget(410, [
            'phone1' => '021999999',
            'customerPic' => [
                ['picCustomerID' => 502, 'greetingID' => 1, 'picName' => 'Joko', 'cellPhone' => null, 'email' => 'joko@', 'flagDefault' => 1, 'flagSendingSOEmail' => 0, 'flagActive' => 1],
            ],
        ]);
        $record = $this->pullAndCompare();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Stopped, $result->outcome);
        $this->assertStringContainsString('Contact "Joko" in db2 has email "joko@", which the ERP refuses', $result->message);
        $this->assertSame([], $this->targetWrites);
        $this->assertSame(SyncMasterStatus::Compared, $record->refresh()->status);
    }

    #[Test]
    public function a_matched_customer_lists_the_fields_and_rows_that_differ(): void
    {
        $this->givenTarget(410, [
            'customerCode' => 'c-041',
            'phone1' => '021999999',
            'customerPic' => [['picCustomerID' => 501, 'greetingID' => 2, 'picName' => 'Rina', 'cellPhone' => '0812000111', 'email' => 'old@example.test', 'flagDefault' => 1, 'flagSendingSOEmail' => 1, 'flagActive' => 1]],
        ]);

        $record = $this->pullAndCompare();

        $this->assertSame(SyncMasterComparison::Different, $record->comparison);
        $this->assertSame(410, $record->target_id);
        $fields = array_column($record->differences, 'field');
        $this->assertSame(['code', 'phone1', 'pics'], $fields);
        $pics = $record->differences[2];
        $this->assertStringContainsString('old@example.test', $pics['target']);
        $this->assertStringContainsString('rina@example.test', $pics['source']);
    }

    #[Test]
    public function a_payment_db2_does_not_share_is_a_difference(): void
    {
        $this->givenTarget(410, [
            'paymentID' => 1,
            'customerPic' => [['picCustomerID' => 501, 'greetingID' => 2, 'picName' => 'Rina', 'cellPhone' => '0812000111', 'email' => 'rina@example.test', 'flagDefault' => 1, 'flagSendingSOEmail' => 1, 'flagActive' => 1]],
            'customerBranch' => [['customerBranchID' => 601, 'branchName' => 'Gudang Cikarang', 'flagActive' => 1]],
            'customerBank' => [['customerBankID' => 701, 'bankName' => 'BCA', 'bankAccountName' => 'PT Sentosa Abadi', 'bankAccountNumber' => '1234567890', 'flagActive' => 1]],
        ]);

        $record = $this->pullAndCompare();

        $this->assertSame(SyncMasterComparison::Different, $record->comparison);
        $this->assertSame([[
            'field' => 'paymentId',
            'label' => 'Payment (1 cash, 2 credit)',
            'target' => '1',
            'source' => '2',
        ]], $record->differences);
    }

    #[Test]
    public function the_same_customer_in_db2_is_same(): void
    {
        $this->givenTarget(410, [
            'customerPic' => [['picCustomerID' => 501, 'greetingID' => 2, 'picName' => 'Rina', 'cellPhone' => '0812000111', 'email' => 'rina@example.test', 'flagDefault' => 1, 'flagSendingSOEmail' => 1, 'flagActive' => 1]],
            'customerBranch' => [['customerBranchID' => 601, 'branchName' => 'Gudang Cikarang', 'flagActive' => 1]],
            'customerBank' => [['customerBankID' => 701, 'bankName' => 'BCA', 'bankAccountName' => 'PT Sentosa Abadi', 'bankAccountNumber' => '1234567890', 'flagActive' => 1]],
        ]);

        $this->assertSame(SyncMasterComparison::Same, $this->pullAndCompare()->comparison);
    }

    #[Test]
    public function create_posts_the_customer_and_keeps_the_new_id(): void
    {
        $record = $this->pullAndCompare();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Create, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $this->assertCount(1, $this->targetWrites);
        $write = $this->targetWrites[0];
        $this->assertSame('POST', $write['method']);
        $this->assertSame('/customer', $write['path']);
        $this->assertSame('PT Sentosa Abadi', $write['body']['customerName']);
        $this->assertSame(20, $write['body']['customerCategoryID']);
        $this->assertSame(80, $write['body']['salesRepID']);
        $this->assertSame(2, $write['body']['paymentID']);
        $this->assertSame([['greetingID' => 2, 'picName' => 'Rina', 'cellPhone' => '0812000111', 'email' => 'rina@example.test', 'flagDefault' => 1, 'flagSendingSOEmail' => 1, 'flagActive' => 1]], $write['body']['customerPic']);
        $this->assertSame(900, $record->refresh()->target_id);
        $this->assertSame(SyncMasterStatus::Synced, $record->status);
    }

    #[Test]
    public function update_sends_the_source_s_payment_and_keeps_db2_s_row_ids_and_every_row_only_db2_has(): void
    {
        $this->givenTarget(410, [
            'phone1' => '021999999',
            'paymentID' => 1,
            'customerPic' => [
                ['picCustomerID' => 501, 'greetingID' => 2, 'picName' => 'rina', 'cellPhone' => '0812000111', 'email' => 'old@example.test', 'flagDefault' => 1, 'flagSendingSOEmail' => 1, 'flagActive' => 1],
                ['picCustomerID' => 502, 'greetingID' => 1, 'picName' => 'Joko', 'cellPhone' => null, 'email' => null, 'flagDefault' => 1, 'flagSendingSOEmail' => 0, 'flagActive' => 1],
            ],
            'customerBranch' => [['customerBranchID' => 601, 'branchName' => 'Gudang Cikarang', 'flagActive' => 1]],
            'customerBank' => [['customerBankID' => 702, 'bankName' => 'Mandiri', 'bankAccountName' => 'PT Sentosa', 'bankAccountNumber' => '999', 'flagActive' => 1]],
        ]);
        $record = $this->pullAndCompare();

        $result = app(SendSyncMaster::class)->handle($record, SyncMasterAction::Update, (string) $record->compared_hash, null);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome, $result->message);
        $write = $this->targetWrites[0];
        $this->assertSame(['PUT', '/customer/410'], [$write['method'], $write['path']]);
        $this->assertSame('021555000', $write['body']['phone1']);
        // The payment is the source's: 1 cash and 2 credit are the same in every company.
        $this->assertSame(2, $write['body']['paymentID']);
        $this->assertSame([
            ['picCustomerID' => 501, 'greetingID' => 2, 'picName' => 'Rina', 'cellPhone' => '0812000111', 'email' => 'rina@example.test', 'flagDefault' => 1, 'flagSendingSOEmail' => 1, 'flagActive' => 1],
            // Only db2 has Joko: kept as it is, no longer the default.
            ['picCustomerID' => 502, 'greetingID' => 1, 'picName' => 'Joko', 'flagDefault' => 0, 'flagSendingSOEmail' => 0, 'flagActive' => 1],
        ], $write['body']['customerPic']);
        $this->assertSame([['customerBranchID' => 601, 'branchName' => 'Gudang Cikarang', 'flagActive' => 1]], $write['body']['customerBranch']);
        $this->assertSame([
            ['bankName' => 'BCA', 'bankAccountName' => 'PT Sentosa Abadi', 'bankAccountNumber' => '1234567890', 'flagActive' => 1],
            ['customerBankID' => 702, 'bankName' => 'Mandiri', 'bankAccountName' => 'PT Sentosa', 'bankAccountNumber' => '999', 'flagActive' => 1],
        ], $write['body']['customerBank']);
    }
}
