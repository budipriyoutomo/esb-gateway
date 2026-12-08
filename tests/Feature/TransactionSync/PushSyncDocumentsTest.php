<?php

namespace Tests\Feature\TransactionSync;

use App\Actions\TransactionSync\PushSyncDocuments;
use App\Jobs\PushSyncDocuments as PushSyncDocumentsJob;
use App\Models\AuditLog;
use App\Models\EsbConnection;
use App\Models\SyncDocument;
use App\Models\SyncDocumentEvent;
use App\Models\SyncRun;
use App\Models\User;
use App\Sync\SyncDocumentStatus;
use App\Sync\SyncDocumentType;
use App\Sync\SyncRunStatus;
use App\Sync\SyncStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Sending validated transactions to the target connection
 * (TODO-sync-transaksi.md Phase 4, Usulan §6.5–6.6).
 *
 * The only step that writes to an ESB. A create is never retried and never
 * repeated on its own: a copy is marked `sending` before the request, and an
 * answer that does not prove what happened leaves it `unconfirmed` for a
 * person to settle. B4 "follow the source status": a document authorized at
 * the source is authorized on the target right after it is created.
 */
class PushSyncDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    private const CREATE_PATH = '/purchase/purchase-request';

    /**
     * How the target answers each create, in order. A Closure may throw.
     *
     * @var list<array{0: int, 1: array<string, mixed>}|\Closure>
     */
    private array $createAnswers = [];

    /**
     * How the target answers each authorize, in order.
     *
     * @var list<array{0: int, 1: array<string, mixed>}|\Closure>
     */
    private array $authorizeAnswers = [];

    private int $created = 0;

    /**
     * Attempts, counted here: a request whose fake throws is not recorded.
     */
    private int $createAttempts = 0;

    private int $authorizeAttempts = 0;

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

        Http::fake(function (Request $request) {
            $url = $request->url();

            if (! str_starts_with($url, self::TARGET_HOST)) {
                throw new RuntimeException('A push must only call the target connection: '.$url);
            }

            $path = (string) parse_url($url, PHP_URL_PATH);

            if ($request->method() === 'POST' && str_ends_with($path, self::CREATE_PATH)) {
                $this->createAttempts++;
                $answer = array_shift($this->createAnswers) ?? [200, $this->ok(['purchaseRequestNum' => sprintf('PRDB2%04d', ++$this->created)])];

                return $this->answer($answer);
            }

            if ($request->method() === 'PATCH' && str_ends_with($path, '/authorize')) {
                $this->authorizeAttempts++;

                return $this->answer(array_shift($this->authorizeAnswers) ?? [200, $this->ok(null)]);
            }

            throw new RuntimeException('Unexpected request: '.$request->method().' '.$url);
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
     * @param  list<array<string, mixed>>  $errors
     * @return array<string, mixed>
     */
    private function refusal(string $code, string $message, array $errors = []): array
    {
        return ['status' => 'fail', 'code' => $code, 'message' => $message, 'result' => null, 'errors' => $errors];
    }

    /**
     * @param  array{0: int, 1: array<string, mixed>}|\Closure  $answer
     */
    private function answer(array|\Closure $answer): mixed
    {
        if ($answer instanceof \Closure) {
            return $answer();
        }

        return Http::response($answer[1], $answer[0]);
    }

    /**
     * A copy validated as ready, with its draft in the target's ids.
     *
     * @param  array<string, mixed>  $columns
     */
    private function ready(string $number = 'PR202603260005', array $columns = []): SyncDocument
    {
        $hash = hash('sha256', $number);

        return SyncDocument::query()->create(array_merge([
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'source_number' => $number,
            'source_date' => '2026-03-26',
            'source_branch_id' => 3,
            'source_branch_name' => 'Outlet Senopati',
            'source_status_id' => 1,
            'source_status_name' => 'New',
            'payload' => ['number' => $number],
            'payload_hash' => $hash,
            'resolved_payload' => [
                'branchId' => 30,
                'date' => '2026-03-26',
                'requiredDate' => '2026-03-28',
                'lines' => [['productDetailId' => 9010, 'requestProcessId' => 11, 'qty' => 24, 'notes' => null]],
                'templateId' => 70,
                'notes' => 'Restock bar [SYNC default: '.$number.']',
                'costCenterId' => null,
                'projectId' => null,
                'isTemplate' => false,
            ],
            'validated_hash' => $hash,
            'validated_at' => now(),
            'status' => SyncDocumentStatus::Ready,
            'pulled_at' => now(),
        ], $columns));
    }

    private function push(?User $actor = null, string $target = 'db2'): SyncRun
    {
        $run = SyncRun::query()->create([
            'step' => SyncStep::Push,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => $target,
            'filters' => [],
            'status' => SyncRunStatus::Running,
            'user_id' => $actor?->id,
            'started_at' => now(),
        ]);

        app(PushSyncDocuments::class)->handle($run);

        return $run->refresh();
    }

    /**
     * @return list<Request>
     */
    private function creates(): array
    {
        return array_values(array_map(
            static fn (array $pair): Request => $pair[0],
            Http::recorded(fn (Request $request): bool => $request->method() === 'POST')->all(),
        ));
    }

    // ------------------------------------------------------------- created

    #[Test]
    public function a_ready_document_is_created_on_the_target_from_its_draft(): void
    {
        $actor = User::factory()->create();
        $document = $this->ready();

        $run = $this->push($actor);
        $document->refresh();

        $this->assertSame(SyncRunStatus::Finished, $run->status);
        $this->assertSame(SyncDocumentStatus::Synced, $document->status);
        $this->assertSame('PRDB20001', $document->target_number);
        $this->assertNotNull($document->sent_at);
        $this->assertNull($document->last_error);
        $this->assertSame($run->id, $document->sync_run_id);
        $this->assertSame(['sent' => 1, 'approved' => 0, 'failed' => 0, 'unconfirmed' => 0, 'skipped' => 0], $run->counts);

        $this->assertCount(1, $this->creates());
        $this->assertSame([
            'branchID' => 30,
            'purchaseRequestDate' => '2026-03-26',
            'requiredDate' => '2026-03-28',
            'isTemplate' => false,
            'purchaseRequestDetails' => [['productDetailID' => 9010, 'requestProcessID' => 11, 'qty' => 24.0]],
            'requestTemplateID' => 70,
            'additionalInfo' => 'Restock bar [SYNC default: PR202603260005]',
        ], $this->creates()[0]->data());
        $this->assertStringContainsString('token-db2', implode(' ', $this->creates()[0]->header('Authorization')));

        $event = SyncDocumentEvent::query()->where('sync_document_id', $document->id)->sole();
        $this->assertSame(['sent', 'ready', 'synced', $actor->id], [$event->event, $event->from_status, $event->to_status, $event->user_id]);
        $this->assertSame(['target_number' => 'PRDB20001'], $event->context);

        $audit = AuditLog::query()->where('action', 'transaction-sync.document-sent')->sole();
        $this->assertSame($actor->id, $audit->actor_id);
        $this->assertSame(['document_type' => 'purchase-request', 'source_connection' => 'default', 'target_connection' => 'db2', 'source_number' => 'PR202603260005', 'target_number' => 'PRDB20001'], $audit->metadata);
    }

    #[Test]
    public function documents_go_in_source_date_then_number_order_and_only_ready_ones_of_the_pair(): void
    {
        $this->ready('PR202603270001', ['source_date' => '2026-03-27']);
        $this->ready('PR202603260009', ['source_date' => '2026-03-26']);
        $this->ready('PR202603260002', ['source_date' => '2026-03-26']);
        $this->ready('PR202603260003', ['status' => SyncDocumentStatus::Blocked]);
        $this->ready('PR202603260004', ['status' => SyncDocumentStatus::Sending]);
        $this->ready('PR202603260006', ['status' => SyncDocumentStatus::Unconfirmed]);
        $this->ready('PR202603260007', ['target_connection' => 'db3']);

        $this->push();

        $this->assertSame(
            ['PR202603260002', 'PR202603260009', 'PR202603270001'],
            array_map(fn (Request $request): string => substr((string) $request->data()['additionalInfo'], -15, 14), $this->creates()),
        );
    }

    #[Test]
    public function a_copy_whose_draft_no_longer_matches_its_payload_is_skipped(): void
    {
        $document = $this->ready(columns: ['validated_hash' => str_repeat('0', 64)]);

        $run = $this->push();

        $this->assertSame([], $this->creates());
        $this->assertSame(SyncDocumentStatus::Ready, $document->refresh()->status);
        $this->assertSame(1, $run->counts['skipped'] ?? null);
    }

    #[Test]
    public function the_same_document_is_never_created_twice(): void
    {
        $document = $this->ready();

        $this->push();
        $this->push();

        $this->assertCount(1, $this->creates());
        $this->assertSame('PRDB20001', $document->refresh()->target_number);
    }

    #[Test]
    public function at_most_a_hundred_documents_go_in_one_run(): void
    {
        for ($i = 1; $i <= PushSyncDocuments::MAX_DOCUMENTS + 1; $i++) {
            $this->ready(sprintf('PR2026032600%03d', $i));
        }

        $run = $this->push();

        $this->assertSame(PushSyncDocuments::MAX_DOCUMENTS, $run->counts['sent'] ?? null);
        $this->assertSame(1, SyncDocument::query()->where('status', SyncDocumentStatus::Ready)->count());
    }

    // ------------------------------------------------------------ approval

    #[Test]
    public function a_document_authorized_at_the_source_is_authorized_on_the_target(): void
    {
        $actor = User::factory()->create();
        $document = $this->ready(columns: ['source_status_id' => 2, 'source_status_name' => 'Authorized']);

        $run = $this->push($actor);
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Approved, $document->status);
        $this->assertNotNull($document->approved_at);
        $this->assertSame(1, $run->counts['approved'] ?? null);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === self::TARGET_HOST.'/purchase/purchase-request/PRDB20001/authorize');

        $this->assertSame(['sent', 'approved'], SyncDocumentEvent::query()->where('sync_document_id', $document->id)->orderBy('id')->pluck('event')->all());
        $this->assertSame($actor->id, AuditLog::query()->where('action', 'transaction-sync.document-approved')->sole()->actor_id);
    }

    #[Test]
    public function a_document_not_authorized_at_the_source_stays_a_draft_on_the_target(): void
    {
        foreach (['New', 'Rejected', 'Finished'] as $i => $status) {
            $this->ready('PR20260326010'.$i, ['source_status_name' => $status]);
        }

        $this->push();

        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH');
        $this->assertSame(3, SyncDocument::query()->where('status', SyncDocumentStatus::Synced)->count());
    }

    #[Test]
    public function a_draft_sent_earlier_is_authorized_once_the_source_authorizes_it(): void
    {
        $document = $this->ready(columns: [
            'status' => SyncDocumentStatus::Synced,
            'target_number' => 'PRDB20077',
            'sent_at' => now(),
            'source_status_name' => 'Authorized',
        ]);

        $this->push();

        $this->assertSame([], $this->creates());
        $this->assertSame(SyncDocumentStatus::Approved, $document->refresh()->status);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/PRDB20077/authorize'));
    }

    #[Test]
    public function a_refused_authorization_leaves_the_document_created_and_the_run_going(): void
    {
        $this->authorizeAnswers[] = [400, $this->refusal('EC03100029', 'document already processed')];
        $first = $this->ready('PR202603260001', ['source_status_name' => 'Authorized']);
        $second = $this->ready('PR202603260002');

        $run = $this->push();
        $first->refresh();

        $this->assertSame(SyncDocumentStatus::Synced, $first->status);
        $this->assertSame('PRDB20001', $first->target_number);
        $this->assertStringStartsWith('Created in db2 as PRDB20001, but authorizing it was refused:', (string) $first->last_error);
        $this->assertSame(SyncDocumentStatus::Synced, $second->refresh()->status);
        $this->assertSame(SyncRunStatus::Finished, $run->status);
        $this->assertSame('approve_failed', SyncDocumentEvent::query()->where('sync_document_id', $first->id)->orderByDesc('id')->value('event'));
    }

    #[Test]
    public function an_unanswered_authorization_is_reported_and_not_repeated_in_the_run(): void
    {
        $this->authorizeAnswers[] = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
        $document = $this->ready(columns: ['source_status_name' => 'Authorized']);

        $this->push();
        $document->refresh();

        $this->assertSame(SyncDocumentStatus::Synced, $document->status);
        $this->assertStringStartsWith('Created in db2 as PRDB20001. Whether it was authorized is unknown:', (string) $document->last_error);
        $this->assertSame(1, $this->authorizeAttempts);
    }

    // ------------------------------------------------------------ failures

    #[Test]
    public function a_refused_create_fails_that_document_with_the_esb_reasons_and_the_run_goes_on(): void
    {
        $this->createAnswers[] = [400, $this->refusal('EC03100003', 'Validation Error', [
            ['attribute' => 'requiredDate', 'field' => 'requiredDate', 'code' => 'EC03100003', 'message' => 'requiredDate must be after today'],
            ['attribute' => 'branchID', 'field' => 'branchID', 'code' => 'EC03100003', 'message' => 'branch is inactive'],
        ])];
        $first = $this->ready('PR202603260001');
        $second = $this->ready('PR202603260002');

        $run = $this->push();
        $first->refresh();

        $this->assertSame(SyncDocumentStatus::Failed, $first->status);
        $this->assertNull($first->target_number);
        $this->assertStringStartsWith('requiredDate: requiredDate must be after today; branchID: branch is inactive (reference: ', (string) $first->last_error);
        $this->assertSame(SyncDocumentStatus::Synced, $second->refresh()->status);
        $this->assertSame(SyncRunStatus::Finished, $run->status);
        $this->assertSame(['sent' => 1, 'approved' => 0, 'failed' => 1, 'unconfirmed' => 0, 'skipped' => 0], $run->counts);
    }

    #[Test]
    public function a_create_without_an_answer_is_unconfirmed_and_stops_the_run(): void
    {
        $this->createAnswers[] = fn () => throw new ConnectionException('cURL error 28: Operation timed out');
        $first = $this->ready('PR202603260001');
        $second = $this->ready('PR202603260002');

        $run = $this->push();
        $first->refresh();

        $this->assertSame(SyncDocumentStatus::Unconfirmed, $first->status);
        $this->assertStringContainsString('may or may not exist in db2', (string) $first->last_error);
        $this->assertSame(SyncDocumentStatus::Ready, $second->refresh()->status);
        $this->assertSame(SyncRunStatus::Stopped, $run->status);
        $this->assertStringContainsString('PR202603260001', (string) $run->stopped_reason);
        $this->assertSame(1, $this->createAttempts, 'A create is never retried.');

        $audit = AuditLog::query()->where('action', 'transaction-sync.document-unconfirmed')->sole();
        $this->assertSame('PR202603260001', $audit->metadata['source_number']);
        $this->assertNotEmpty($audit->metadata['correlation_id']);
    }

    #[Test]
    public function a_server_error_on_create_is_unconfirmed_too(): void
    {
        $this->createAnswers[] = [500, $this->refusal('EC03100099', 'Internal error')];
        $document = $this->ready();

        $this->push();

        $this->assertSame(SyncDocumentStatus::Unconfirmed, $document->refresh()->status);
        $this->assertCount(1, $this->creates());
    }

    #[Test]
    public function a_create_confirmed_without_a_document_number_is_unconfirmed(): void
    {
        $this->createAnswers[] = [200, $this->ok(['purchaseRequestNum' => ''])];
        $document = $this->ready();

        $run = $this->push();

        $this->assertSame(SyncDocumentStatus::Unconfirmed, $document->refresh()->status);
        $this->assertSame(SyncRunStatus::Stopped, $run->status);
    }

    #[Test]
    public function a_refused_token_puts_the_document_back_and_stops_the_run(): void
    {
        $this->createAnswers[] = [403, $this->refusal('EC03100002', 'Forbidden')];
        $first = $this->ready('PR202603260001');
        $second = $this->ready('PR202603260002');

        $run = $this->push();

        $this->assertSame(SyncDocumentStatus::Ready, $first->refresh()->status);
        $this->assertSame(SyncDocumentStatus::Ready, $second->refresh()->status);
        $this->assertSame(SyncRunStatus::Stopped, $run->status);
        $this->assertStringStartsWith('Push stopped:', (string) $run->stopped_reason);
        $this->assertCount(1, $this->creates());
    }

    #[Test]
    public function a_target_that_is_not_configured_sends_nothing_and_stops_the_run(): void
    {
        EsbConnection::query()->where('connection', 'db2')->update(['is_active' => false]);
        $document = $this->ready();

        $run = $this->push();

        $this->assertSame(0, $this->createAttempts);
        $this->assertSame(SyncDocumentStatus::Ready, $document->refresh()->status);
        $this->assertSame(SyncRunStatus::Stopped, $run->status);
        $this->assertStringStartsWith('Push stopped:', (string) $run->stopped_reason);
    }

    #[Test]
    public function a_push_job_that_dies_leaves_what_it_was_sending_unconfirmed(): void
    {
        $run = SyncRun::query()->create([
            'step' => SyncStep::Push,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'filters' => [],
            'status' => SyncRunStatus::Running,
            'started_at' => now(),
        ]);
        $sending = $this->ready('PR202603260001', ['status' => SyncDocumentStatus::Sending, 'sync_run_id' => $run->id]);
        $other = $this->ready('PR202603260002', ['status' => SyncDocumentStatus::Sending]);

        (new PushSyncDocumentsJob($run->id))->failed(new RuntimeException('worker killed'));

        $this->assertSame(SyncRunStatus::Stopped, $run->refresh()->status);
        $this->assertSame(SyncDocumentStatus::Unconfirmed, $sending->refresh()->status);
        $this->assertSame(SyncDocumentStatus::Sending, $other->refresh()->status);
    }

    #[Test]
    public function a_copy_left_sending_too_long_is_settled_as_unconfirmed(): void
    {
        $stale = $this->ready('PR202603260001', ['status' => SyncDocumentStatus::Sending]);
        $stale->forceFill(['updated_at' => now()->subMinutes(61)])->saveQuietly();
        $recent = $this->ready('PR202603260002', ['status' => SyncDocumentStatus::Sending]);

        $this->artisan('transaction-sync:settle-stale')->assertSuccessful();

        $this->assertSame(SyncDocumentStatus::Unconfirmed, $stale->refresh()->status);
        $this->assertSame(SyncDocumentStatus::Sending, $recent->refresh()->status);
        $this->assertSame('unconfirmed', SyncDocumentEvent::query()->where('sync_document_id', $stale->id)->value('event'));
    }
}
