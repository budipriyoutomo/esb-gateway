<?php

namespace Tests\Feature\MasterSync;

use App\Actions\MasterSync\CompareSyncMasters;
use App\Actions\MasterSync\PullSyncMasters;
use App\Actions\MasterSync\SendSyncMaster;
use App\Actions\MasterSync\StartMasterSyncRun;
use App\Actions\MasterSync\SyncMasterSendOutcome;
use App\Actions\MasterSync\SyncMasterSendResult;
use App\Audit\AuditAction;
use App\Models\AuditLog;
use App\Models\EsbConnection;
use App\Models\SyncMasterRecord;
use App\Models\SyncMasterRecordEvent;
use App\Models\SyncMasterRun;
use App\Models\User;
use App\Sync\Masters\SyncMasterAction;
use App\Sync\Masters\SyncMasterComparison;
use App\Sync\Masters\SyncMasterStatus;
use App\Sync\Masters\SyncMasterStep;
use App\Sync\Masters\SyncMasterType;
use App\Sync\SyncRunStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Master sync of supplier categories from db1 (default) to db2 (ADR-036,
 * TODO-master-sync.md Phases M1–M4).
 *
 * A pull reads only the source. A comparison reads only. A send writes once,
 * with the action the operator chose, and only after checking that what the
 * operator saw still holds.
 */
class SupplierCategoryMasterSyncTest extends TestCase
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

    private bool $sourceFails = false;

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
                    throw new RuntimeException('Nothing may be written to the source: '.$request->method().' '.$url);
                }

                if ($this->sourceFails) {
                    return Http::response($this->refusal('EC03100099', 'Internal error'), 500);
                }

                return Http::response($this->listEnvelope($this->sourceRows, $query));
            }

            if (! str_starts_with($url, self::TARGET_HOST)) {
                throw new RuntimeException('Unexpected host: '.$url);
            }

            $this->assertSame('Bearer token-db2', $request->header('Authorization')[0] ?? null);

            if ($request->method() === 'GET') {
                $name = (string) ($query['supplierCategoryName'] ?? '');
                $rows = array_values(array_filter(
                    $this->targetRows,
                    static fn (array $row): bool => $name === '' || stripos((string) $row['supplierCategoryName'], $name) !== false,
                ));

                return Http::response($this->listEnvelope($rows, $query));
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

    private function givenSource(int $id, string $name, int $active = 1): void
    {
        $this->sourceRows[] = ['supplierCategoryID' => $id, 'supplierCategoryName' => $name, 'flagActive' => $active];
    }

    private function givenTarget(int $id, string $name, int $active = 1): void
    {
        $this->targetRows[] = ['supplierCategoryID' => $id, 'supplierCategoryName' => $name, 'flagActive' => $active];
    }

    private function startRun(SyncMasterStep $step, ?User $actor = null): SyncMasterRun
    {
        $run = app(StartMasterSyncRun::class)->start($step, SyncMasterType::SupplierCategory, 'default', 'db2', [], $actor?->id);
        $this->assertNotNull($run);

        return $run;
    }

    private function pull(?User $actor = null): SyncMasterRun
    {
        $run = $this->startRun(SyncMasterStep::Pull, $actor);
        app(PullSyncMasters::class)->handle($run);

        return $run->refresh();
    }

    private function compare(): SyncMasterRun
    {
        $run = $this->startRun(SyncMasterStep::Compare);
        app(CompareSyncMasters::class)->handle($run);

        return $run->refresh();
    }

    private function record(string $key): SyncMasterRecord
    {
        return SyncMasterRecord::query()->where('source_key', $key)->firstOrFail();
    }

    // ---- Pull -----------------------------------------------------------

    #[Test]
    public function a_pull_stores_every_source_category_keyed_by_its_normalised_name(): void
    {
        $this->givenSource(5, 'Bahan Pokok');
        $this->givenSource(6, '  Minuman   Dingin ');

        $run = $this->pull();

        $this->assertSame(SyncRunStatus::Finished, $run->status);
        $this->assertSame(['new' => 2, 'repulled' => 0, 'unchanged' => 0, 'held' => 0, 'duplicate' => 0], $run->counts);

        $record = $this->record('bahan pokok');
        $this->assertSame(SyncMasterType::SupplierCategory, $record->master_type);
        $this->assertSame('default', $record->source_connection);
        $this->assertSame('db2', $record->target_connection);
        $this->assertSame(5, $record->source_id);
        $this->assertSame('Bahan Pokok', $record->source_label);
        $this->assertSame(['id' => 5, 'name' => 'Bahan Pokok', 'active' => true], $record->payload);
        $this->assertSame(SyncMasterStatus::Pulled, $record->status);
        $this->assertNull($record->comparison);

        $this->assertSame('Minuman   Dingin', $this->record('minuman dingin')->source_label);
        $this->assertSame([], $this->targetWrites);
    }

    #[Test]
    public function pulling_again_leaves_unchanged_records_and_replaces_changed_ones(): void
    {
        $this->givenSource(5, 'Bahan Pokok');
        $this->pull();
        $this->compare();

        $this->sourceRows[0]['flagActive'] = 0;
        $run = $this->pull();

        $this->assertSame(['new' => 0, 'repulled' => 1, 'unchanged' => 0, 'held' => 0, 'duplicate' => 0], $run->counts);
        $record = $this->record('bahan pokok');
        $this->assertSame(SyncMasterStatus::Pulled, $record->status);
        $this->assertNull($record->comparison, 'A new payload has to be compared again.');
        $this->assertNull($record->compared_hash);
        $this->assertFalse($record->payload['active']);

        $run = $this->pull();
        $this->assertSame(['new' => 0, 'repulled' => 0, 'unchanged' => 1, 'held' => 0, 'duplicate' => 0], $run->counts);
    }

    #[Test]
    public function a_pull_does_not_replace_a_record_whose_send_is_unsettled(): void
    {
        $this->givenSource(5, 'Bahan Pokok');
        $this->pull();
        $this->record('bahan pokok')->update(['status' => SyncMasterStatus::Unconfirmed]);

        $this->sourceRows[0]['flagActive'] = 0;
        $run = $this->pull();

        $this->assertSame(1, $run->counts['held']);
        $record = $this->record('bahan pokok');
        $this->assertSame(SyncMasterStatus::Unconfirmed, $record->status);
        $this->assertTrue($record->payload['active']);
        $this->assertTrue(SyncMasterRecordEvent::query()->where('event', 'source_changed')->exists());
    }

    #[Test]
    public function an_esb_failure_stops_the_pull(): void
    {
        $this->sourceFails = true;

        $run = $this->pull();

        $this->assertSame(SyncRunStatus::Stopped, $run->status);
        $this->assertStringStartsWith('Pull stopped:', (string) $run->stopped_reason);
    }

    // ---- Compare --------------------------------------------------------

    #[Test]
    public function a_comparison_tells_new_same_different_ambiguous_and_blocked_apart(): void
    {
        $this->givenSource(1, 'Bahan Pokok');      // not on db2
        $this->givenSource(2, 'Minuman');          // same on db2
        $this->givenSource(3, 'Sayur Segar');      // db2 has "sayur segar"
        $this->givenSource(4, 'Daging');           // db2 has it twice
        $this->givenSource(5, 'Lama', active: 0);  // inactive in db1
        $this->givenTarget(20, 'Minuman');
        $this->givenTarget(21, 'Minuman Dingin');  // a search hit, not a key match
        $this->givenTarget(30, 'sayur  segar');
        $this->givenTarget(40, 'Daging');
        $this->givenTarget(41, 'DAGING');
        $this->pull();

        $run = $this->compare();

        $this->assertSame(SyncRunStatus::Finished, $run->status);
        $this->assertSame(['new' => 1, 'different' => 1, 'same' => 1, 'ambiguous' => 1, 'blocked' => 1, 'skipped' => 0], $run->counts);

        $new = $this->record('bahan pokok');
        $this->assertSame(SyncMasterComparison::New, $new->comparison);
        $this->assertSame(SyncMasterStatus::Compared, $new->status);
        $this->assertNull($new->target_id);
        $this->assertSame(['name' => 'Bahan Pokok'], $new->draft);
        $this->assertNotNull($new->compared_hash);
        $this->assertSame([SyncMasterAction::Create], $new->availableActions());

        $same = $this->record('minuman');
        $this->assertSame(SyncMasterComparison::Same, $same->comparison);
        $this->assertSame(20, $same->target_id);
        $this->assertSame([], $same->availableActions());

        $different = $this->record('sayur segar');
        $this->assertSame(SyncMasterComparison::Different, $different->comparison);
        $this->assertSame(30, $different->target_id);
        $this->assertSame(['id' => 30, 'name' => 'sayur  segar', 'active' => true], $different->target_snapshot);
        $this->assertSame([['field' => 'name', 'label' => 'Name', 'target' => 'sayur  segar', 'source' => 'Sayur Segar']], $different->differences);
        $this->assertSame([SyncMasterAction::Update, SyncMasterAction::Create], $different->availableActions());

        $ambiguous = $this->record('daging');
        $this->assertSame(SyncMasterComparison::Ambiguous, $ambiguous->comparison);
        $this->assertNull($ambiguous->target_id);
        $this->assertSame(['db2 has 2 supplier categories with this key: Daging (id 40), DAGING (id 41). Leave one, then compare again.'], $ambiguous->block_reasons);

        $blocked = $this->record('lama');
        $this->assertSame(SyncMasterComparison::Blocked, $blocked->comparison);
        $this->assertSame(['Lama is inactive in default. The sync does not create or change inactive data.'], $blocked->block_reasons);

        $this->assertSame([], $this->targetWrites);
    }

    #[Test]
    public function a_comparison_notes_that_the_target_record_is_inactive(): void
    {
        $this->givenSource(1, 'Minuman');
        $this->givenTarget(20, 'Minuman', active: 0);
        $this->pull();

        $this->compare();

        $record = $this->record('minuman');
        $this->assertSame(SyncMasterComparison::Same, $record->comparison);
        $this->assertSame(['Minuman is inactive in db2. The sync does not restore it.'], $record->notes);
    }

    #[Test]
    public function a_comparison_skips_records_whose_send_is_unsettled(): void
    {
        $this->givenSource(1, 'Bahan Pokok');
        $this->pull();
        $this->record('bahan pokok')->update(['status' => SyncMasterStatus::Sending]);

        $run = $this->compare();

        $this->assertSame(1, $run->counts['skipped']);
        $this->assertNull($this->record('bahan pokok')->comparison);
    }

    // ---- Send -----------------------------------------------------------

    private function send(SyncMasterRecord $record, SyncMasterAction $action, ?string $hash = null, ?User $actor = null): SyncMasterSendResult
    {
        return app(SendSyncMaster::class)->handle($record, $action, $hash ?? (string) $record->compared_hash, $actor?->id);
    }

    #[Test]
    public function create_makes_the_record_on_the_target_and_remembers_its_id(): void
    {
        $actor = User::factory()->create();
        $this->givenSource(1, 'Bahan Pokok');
        $this->pull();
        $this->compare();

        $result = $this->send($this->record('bahan pokok'), SyncMasterAction::Create, actor: $actor);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome);
        $this->assertSame([['method' => 'POST', 'path' => '/supplier/category/', 'body' => ['supplierCategoryName' => 'Bahan Pokok']]], $this->targetWrites);

        $record = $this->record('bahan pokok');
        $this->assertSame(SyncMasterStatus::Synced, $record->status);
        $this->assertSame(SyncMasterAction::Create, $record->chosen_action);
        $this->assertSame(900, $record->target_id);
        $this->assertNotNull($record->sent_at);

        $this->assertTrue(SyncMasterRecordEvent::query()->where('event', 'sent')->where('user_id', $actor->id)->exists());
        $audit = AuditLog::query()->where('action', AuditAction::MasterSyncRecordSent->value)->sole();
        $this->assertSame($actor->id, $audit->actor_id);
        $this->assertSame('create', $audit->metadata['action']);
        $this->assertSame(900, $audit->metadata['target_id']);

        $send = SyncMasterRun::query()->where('step', SyncMasterStep::Send)->sole();
        $this->assertSame(SyncRunStatus::Finished, $send->status);
    }

    #[Test]
    public function update_overwrites_the_matched_target_record(): void
    {
        $this->givenSource(3, 'Sayur Segar');
        $this->givenTarget(30, 'sayur segar');
        $this->pull();
        $this->compare();

        $result = $this->send($this->record('sayur segar'), SyncMasterAction::Update);

        $this->assertSame(SyncMasterSendOutcome::Sent, $result->outcome);
        $this->assertSame([['method' => 'PUT', 'path' => '/supplier/category/30', 'body' => ['supplierCategoryName' => 'Sayur Segar']]], $this->targetWrites);
        $record = $this->record('sayur segar');
        $this->assertSame(SyncMasterStatus::Synced, $record->status);
        $this->assertSame(SyncMasterAction::Update, $record->chosen_action);
        $this->assertSame(30, $record->target_id);
    }

    #[Test]
    public function an_action_the_comparison_does_not_offer_is_refused_without_a_write(): void
    {
        $this->givenSource(1, 'Bahan Pokok');
        $this->givenSource(2, 'Minuman');
        $this->givenTarget(20, 'Minuman');
        $this->pull();
        $this->compare();

        $update = $this->send($this->record('bahan pokok'), SyncMasterAction::Update);
        $create = $this->send($this->record('minuman'), SyncMasterAction::Create);

        $this->assertSame(SyncMasterSendOutcome::NotAllowed, $update->outcome);
        $this->assertSame(SyncMasterSendOutcome::NotAllowed, $create->outcome);
        $this->assertSame([], $this->targetWrites);
        $this->assertSame(SyncMasterStatus::Compared, $this->record('bahan pokok')->status);
    }

    #[Test]
    public function a_send_is_refused_when_the_target_changed_since_the_operator_looked(): void
    {
        $this->givenSource(1, 'Bahan Pokok');
        $this->pull();
        $this->compare();
        $seen = (string) $this->record('bahan pokok')->compared_hash;

        // Someone created it in db2 meanwhile.
        $this->givenTarget(77, 'bahan pokok');

        $result = $this->send($this->record('bahan pokok'), SyncMasterAction::Create, $seen);

        $this->assertSame(SyncMasterSendOutcome::Stale, $result->outcome);
        $this->assertSame([], $this->targetWrites);
        $record = $this->record('bahan pokok');
        $this->assertSame(SyncMasterComparison::Different, $record->comparison, 'The record shows what db2 holds now.');
        $this->assertSame(77, $record->target_id);
        $this->assertNotSame($seen, $record->compared_hash);
    }

    #[Test]
    public function a_refusal_for_the_record_s_own_sake_marks_it_failed_with_the_esb_s_reasons(): void
    {
        $this->givenSource(1, 'Bahan Pokok');
        $this->pull();
        $this->compare();
        $this->writeAnswers[] = [400, $this->refusal('EC03100003', 'Validation Error', [
            ['attribute' => 'supplierCategoryName', 'field' => 'supplierCategoryName', 'code' => 'EC03100003', 'message' => 'name already exists'],
        ])];

        $result = $this->send($this->record('bahan pokok'), SyncMasterAction::Create);

        $this->assertSame(SyncMasterSendOutcome::Failed, $result->outcome);
        $record = $this->record('bahan pokok');
        $this->assertSame(SyncMasterStatus::Failed, $record->status);
        $this->assertStringContainsString('supplierCategoryName: name already exists', (string) $record->last_error);
        $this->assertSame($record->comparison?->actions(), $record->availableActions(), 'A failed record may be sent again.');
    }

    #[Test]
    public function no_clear_answer_leaves_the_record_unconfirmed_and_never_retries(): void
    {
        $this->givenSource(1, 'Bahan Pokok');
        $this->pull();
        $this->compare();
        $this->writeAnswers[] = [500, $this->refusal('EC03100099', 'Internal error')];

        $result = $this->send($this->record('bahan pokok'), SyncMasterAction::Create);

        $this->assertSame(SyncMasterSendOutcome::Unconfirmed, $result->outcome);
        $this->assertCount(1, $this->targetWrites);
        $record = $this->record('bahan pokok');
        $this->assertSame(SyncMasterStatus::Unconfirmed, $record->status);
        $this->assertSame([], $record->availableActions());
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::MasterSyncRecordUnconfirmed->value)->exists());

        // Nor can it be sent again until someone settles it.
        $again = $this->send($record, SyncMasterAction::Create);
        $this->assertSame(SyncMasterSendOutcome::NotAllowed, $again->outcome);
        $this->assertCount(1, $this->targetWrites);
    }

    #[Test]
    public function a_create_confirmed_without_an_id_is_unconfirmed(): void
    {
        $this->givenSource(1, 'Bahan Pokok');
        $this->pull();
        $this->compare();
        $this->writeAnswers[] = [200, $this->ok(null)];

        $result = $this->send($this->record('bahan pokok'), SyncMasterAction::Create);

        $this->assertSame(SyncMasterSendOutcome::Unconfirmed, $result->outcome);
        $this->assertSame(SyncMasterStatus::Unconfirmed, $this->record('bahan pokok')->status);
    }

    #[Test]
    public function a_refusal_every_record_would_share_puts_the_record_back_without_failing_it(): void
    {
        $this->givenSource(1, 'Bahan Pokok');
        $this->pull();
        $this->compare();
        $this->writeAnswers[] = [403, $this->refusal('EC03100002', 'Forbidden')];

        $result = $this->send($this->record('bahan pokok'), SyncMasterAction::Create);

        $this->assertSame(SyncMasterSendOutcome::Stopped, $result->outcome);
        $record = $this->record('bahan pokok');
        $this->assertSame(SyncMasterStatus::Compared, $record->status);
        $this->assertSame([SyncMasterAction::Create], $record->availableActions());
    }

    #[Test]
    public function only_one_run_per_type_and_pair_at_a_time(): void
    {
        $this->givenSource(1, 'Bahan Pokok');
        $this->pull();
        $this->compare();
        $this->startRun(SyncMasterStep::Pull); // still running

        $result = $this->send($this->record('bahan pokok'), SyncMasterAction::Create);

        $this->assertSame(SyncMasterSendOutcome::Busy, $result->outcome);
        $this->assertSame([], $this->targetWrites);
        $this->assertNull(app(StartMasterSyncRun::class)->start(SyncMasterStep::Compare, SyncMasterType::SupplierCategory, 'default', 'db2', [], null));
    }
}
