<?php

namespace Tests\Feature\MasterSync;

use App\Actions\MasterSync\CompareSyncMasters;
use App\Actions\MasterSync\PullSyncMasters;
use App\Actions\MasterSync\StartMasterSyncRun;
use App\Authorization\Role;
use App\Models\EsbConnection;
use App\Models\SyncMasterRecord;
use App\Models\SyncMasterRun;
use App\Models\User;
use App\Sync\Masters\SyncMasterComparison;
use App\Sync\Masters\SyncMasterStatus;
use App\Sync\Masters\SyncMasterStep;
use App\Sync\Masters\SyncMasterType;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Sending several master records at once (TODO-master-sync.md M3, ADR-036).
 *
 * The operator ticks records on the list and chooses one action for all of
 * them: Create for records db2 lacks, Update for records that differ. Each
 * record is still compared again and checked against what the list showed;
 * the batch is one send run and stops at the first send whose outcome is not
 * known.
 */
class MasterSyncBulkSendTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    /** @var list<array<string, mixed>> */
    private array $sourceRows = [];

    /** @var list<array<string, mixed>> */
    private array $targetRows = [];

    /**
     * Answers for the next target writes, in order. Empty: the write succeeds.
     *
     * @var list<array{0: int, 1: array<string, mixed>}>
     */
    private array $writeAnswers = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    private array $targetWrites = [];

    private int $nextTargetId = 900;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->seed(RolePermissionSeeder::class);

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

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if (str_starts_with($url, self::SOURCE_HOST)) {
                if ($request->method() !== 'GET') {
                    throw new RuntimeException('Nothing may be written to the source: '.$request->method().' '.$url);
                }

                return Http::response($this->listEnvelope($this->sourceRows, $query));
            }

            if (! str_starts_with($url, self::TARGET_HOST)) {
                throw new RuntimeException('Unexpected host: '.$url);
            }

            if ($request->method() === 'GET') {
                return Http::response($this->listEnvelope($this->targetRows, $query));
            }

            $body = $request->data();
            $this->targetWrites[] = ['method' => $request->method(), 'path' => substr($path, strlen('/db2-core')), 'body' => $body];

            if ($this->writeAnswers !== []) {
                [$status, $answer] = array_shift($this->writeAnswers);

                return Http::response($answer, $status);
            }

            if ($request->method() === 'POST') {
                $id = $this->nextTargetId++;
                $this->targetRows[] = ['supplierCategoryID' => $id, 'supplierCategoryName' => $body['supplierCategoryName'], 'flagActive' => 1];

                return Http::response($this->ok(['supplierCategoryID' => $id]));
            }

            $id = (int) basename($path);

            foreach ($this->targetRows as $index => $row) {
                if ($row['supplierCategoryID'] === $id) {
                    $this->targetRows[$index]['supplierCategoryName'] = $body['supplierCategoryName'];
                }
            }

            return Http::response($this->ok(null));
        });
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
     * @param  list<array<string, mixed>>  $errors
     * @return array<string, mixed>
     */
    private function refusal(string $code, string $message, array $errors = []): array
    {
        return ['status' => 'fail', 'code' => $code, 'message' => $message, 'result' => null, 'errors' => $errors];
    }

    /**
     * Source categories by id and name; db2 holds the ones given there.
     *
     * @param  array<int, string>  $source
     * @param  array<int, string>  $target
     */
    private function given(array $source, array $target = []): void
    {
        foreach ($source as $id => $name) {
            $this->sourceRows[] = ['supplierCategoryID' => $id, 'supplierCategoryName' => $name, 'flagActive' => 1];
        }

        foreach ($target as $id => $name) {
            $this->targetRows[] = ['supplierCategoryID' => $id, 'supplierCategoryName' => $name, 'flagActive' => 1];
        }

        foreach ([SyncMasterStep::Pull, SyncMasterStep::Compare] as $step) {
            $run = app(StartMasterSyncRun::class)->start($step, SyncMasterType::SupplierCategory, 'default', 'db2', [], null);
            $this->assertNotNull($run);
            $step === SyncMasterStep::Pull ? app(PullSyncMasters::class)->handle($run) : app(CompareSyncMasters::class)->handle($run);
        }
    }

    private function record(string $key): SyncMasterRecord
    {
        return SyncMasterRecord::query()->where('source_key', $key)->firstOrFail();
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::SuperAdmin->value);

        return $user;
    }

    /**
     * @param  list<SyncMasterRecord>  $records
     * @param  array<int, string>  $hashes  Overrides of what the list showed, by record id.
     * @return TestResponse<Response>
     */
    private function sendMany(string $action, array $records, array $hashes = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->admin())->post(route('master-sync.send-many'), [
            'master_type' => 'supplier-category',
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'action' => $action,
            'records' => array_map(static fn (SyncMasterRecord $record): array => [
                'id' => $record->id,
                'compared_hash' => $hashes[$record->id] ?? $record->compared_hash,
            ], $records),
        ]);
    }

    #[Test]
    public function every_ticked_new_record_is_created_in_one_send_run(): void
    {
        $this->given([1 => 'Bahan Pokok', 2 => 'Sayur', 3 => 'Buah']);

        $this->sendMany('create', [$this->record('bahan pokok'), $this->record('sayur'), $this->record('buah')])
            ->assertRedirect(route('master-sync.index', ['type' => 'supplier-category']))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success')
            ->assertSessionHas('inertia.flash_data.toast.message', 'Create in db2: 3 sent.');

        $this->assertCount(3, $this->targetWrites);
        $this->assertSame(['POST', 'POST', 'POST'], array_column($this->targetWrites, 'method'));
        $this->assertSame(SyncMasterStatus::Synced, $this->record('buah')->status);

        $run = SyncMasterRun::query()->where('step', SyncMasterStep::Send)->sole();
        $this->assertSame(['sent' => 3], $run->counts);
        $this->assertNotNull($run->user_id);
    }

    #[Test]
    public function a_record_that_changed_since_the_list_was_shown_is_skipped_and_the_rest_sent(): void
    {
        $this->given([1 => 'Bahan Pokok', 2 => 'Sayur']);
        $stale = $this->record('bahan pokok');

        $this->sendMany('create', [$stale, $this->record('sayur')], [$stale->id => str_repeat('0', 64)])
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning')
            ->assertSessionHas('inertia.flash_data.toast.message', 'Create in db2: 1 sent, 1 changed since you looked (review it again).');

        $this->assertCount(1, $this->targetWrites);
        $this->assertSame('Sayur', $this->targetWrites[0]['body']['supplierCategoryName']);
        $this->assertSame(SyncMasterStatus::Compared, $this->record('bahan pokok')->status);
    }

    #[Test]
    public function update_goes_to_records_that_differ_and_create_is_never_sent_in_bulk_to_one_db2_already_has(): void
    {
        $this->given([1 => 'Bahan Pokok', 2 => 'Sayur'], [30 => 'bahan pokok']);
        $different = $this->record('bahan pokok');
        $this->assertSame(SyncMasterComparison::Different, $different->comparison);

        $this->sendMany('create', [$different, $this->record('sayur')])
            ->assertSessionHas('inertia.flash_data.toast.message', 'Create in db2: 1 sent, 1 not offered for a bulk create (open it to choose).');
        $this->assertCount(1, $this->targetWrites);

        $this->sendMany('update', [$this->record('bahan pokok')])
            ->assertSessionHas('inertia.flash_data.toast.message', 'Update in db2: 1 sent.');
        $this->assertSame(['method' => 'PUT', 'path' => '/supplier/category/30'], array_intersect_key($this->targetWrites[1], ['method' => true, 'path' => true]));
    }

    #[Test]
    public function a_refused_record_fails_and_the_batch_goes_on(): void
    {
        $this->given([1 => 'Bahan Pokok', 2 => 'Sayur']);
        $this->writeAnswers[] = [400, $this->refusal('EC03100003', 'Validation Error', [
            ['attribute' => 'supplierCategoryName', 'field' => 'supplierCategoryName', 'code' => 'EC03100003', 'message' => 'name already exists'],
        ])];

        $this->sendMany('create', [$this->record('bahan pokok'), $this->record('sayur')])
            ->assertSessionHas('inertia.flash_data.toast.type', 'error')
            ->assertSessionHas('inertia.flash_data.toast.message', 'Create in db2: 1 sent, 1 refused by db2 (the reason is on the record).');

        $this->assertCount(2, $this->targetWrites);
        $this->assertSame(SyncMasterStatus::Failed, $this->record('bahan pokok')->status);
        $this->assertSame(SyncMasterStatus::Synced, $this->record('sayur')->status);
    }

    #[Test]
    public function a_send_with_no_clear_answer_stops_the_batch(): void
    {
        $this->given([1 => 'Bahan Pokok', 2 => 'Sayur', 3 => 'Buah']);
        $this->writeAnswers[] = [500, $this->refusal('EC03100099', 'Internal error')];

        $response = $this->sendMany('create', [$this->record('bahan pokok'), $this->record('sayur'), $this->record('buah')])
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        $message = (string) session('inertia.flash_data.toast.message');
        $this->assertStringStartsWith('Create in db2: 1 unconfirmed, 2 not sent. Stopped at "Bahan Pokok": ', $message);
        $response->assertRedirect();

        $this->assertCount(1, $this->targetWrites);
        $this->assertSame(SyncMasterStatus::Unconfirmed, $this->record('bahan pokok')->status);
        $this->assertSame(SyncMasterStatus::Compared, $this->record('sayur')->status);
        $run = SyncMasterRun::query()->where('step', SyncMasterStep::Send)->sole();
        $this->assertSame(['unconfirmed' => 1, 'not_sent' => 2], $run->counts);
    }

    #[Test]
    public function the_batch_names_records_of_its_own_type_and_pair_only_and_at_most_fifty(): void
    {
        $this->given([1 => 'Bahan Pokok']);
        $other = SyncMasterRecord::query()->create([
            'master_type' => SyncMasterType::Customer,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'source_key' => 'c-1',
            'source_id' => 1,
            'source_label' => 'Customer 1',
            'payload' => ['id' => 1],
            'payload_hash' => str_repeat('a', 64),
            'status' => SyncMasterStatus::Compared,
            'compared_hash' => str_repeat('b', 64),
            'pulled_at' => now(),
        ]);

        $this->sendMany('create', [$this->record('bahan pokok'), $other])->assertSessionHasErrors('records');
        $this->sendMany('create', array_fill(0, 51, $this->record('bahan pokok')))->assertSessionHasErrors('records');
        $this->sendMany('delete', [$this->record('bahan pokok')])->assertSessionHasErrors('action');
        $this->assertSame([], $this->targetWrites);
    }

    #[Test]
    public function only_people_who_may_run_master_sync_can_send(): void
    {
        $this->given([1 => 'Bahan Pokok']);

        $this->sendMany('create', [$this->record('bahan pokok')], [], User::factory()->create())->assertForbidden();
        $this->assertSame([], $this->targetWrites);
    }
}
