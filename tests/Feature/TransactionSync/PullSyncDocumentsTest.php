<?php

namespace Tests\Feature\TransactionSync;

use App\Actions\TransactionSync\PullSyncDocuments;
use App\Actions\TransactionSync\StartSyncRun;
use App\Jobs\PullSyncDocuments as PullSyncDocumentsJob;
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
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Fixtures\CorePurchaseRequest;
use Tests\TestCase;

/**
 * Pulling transactions from the source connection into the gateway
 * (TODO-sync-transaksi.md Phase 2, ADR-035).
 *
 * A pull only reads, and only from the source connection. What it stores is
 * the evidence of what will later be sent to the target, so it must never
 * silently replace a copy that has already been sent.
 */
class PullSyncDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE_HOST = 'https://stg7.esb.co.id/core-int';

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

    /**
     * Detail responses by document number. Tests change these between pulls.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $details = [];

    /**
     * @var list<array<string, mixed>>
     */
    private array $rows = [];

    private ?string $failOnDetail = null;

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

        $this->fakeSource();
    }

    /**
     * The source answers list pages of 100 from $rows, and details from
     * $details. Anything sent to the target fails the test.
     */
    private function fakeSource(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (! str_starts_with($url, self::SOURCE_HOST)) {
                throw new RuntimeException('A pull must not call anything but the source connection: '.$url);
            }

            $path = (string) parse_url($url, PHP_URL_PATH);
            $number = basename($path);

            if (str_ends_with($path, CorePurchaseRequest::PATH)) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $page = (int) ($query['page'] ?? 1);
                $limit = (int) ($query['limit'] ?? 100);

                return Http::response(CorePurchaseRequest::listResponse(
                    array_slice($this->rows, ($page - 1) * $limit, $limit),
                    count($this->rows),
                    $page,
                    $limit,
                ));
            }

            if ($number === $this->failOnDetail) {
                return Http::response(['code' => 'EC03100099', 'message' => 'Internal error', 'status' => 'fail', 'result' => null], 500);
            }

            return Http::response($this->details[$number] ?? CorePurchaseRequest::notFoundResponse($path));
        });
    }

    private function givenDocument(string $number, array $detailOverrides = [], array $lineOverrides = []): void
    {
        $this->rows = array_values(array_filter(
            $this->rows,
            fn (array $row): bool => $row['purchaseRequestNum'] !== $number,
        ));
        $this->rows[] = CorePurchaseRequest::row($number);
        $this->details[$number] = CorePurchaseRequest::detailResponse($number, $detailOverrides, $lineOverrides);
    }

    private function pull(?User $actor = null, string $target = 'db2'): SyncRun
    {
        $run = SyncRun::query()->create([
            'step' => SyncStep::Pull,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => $target,
            'filters' => ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_ids' => []],
            'status' => SyncRunStatus::Running,
            'user_id' => $actor?->id,
            'started_at' => now(),
        ]);

        app(PullSyncDocuments::class)->handle($run);

        return $run->refresh();
    }

    private function document(string $number): SyncDocument
    {
        return SyncDocument::query()->where('source_number', $number)->sole();
    }

    // ------------------------------------------------------------ storing

    #[Test]
    public function a_new_document_is_stored_as_pulled_with_its_payload_and_hash(): void
    {
        $this->givenDocument('PR202603260005');
        $actor = User::factory()->create();

        $run = $this->pull($actor);

        $document = $this->document('PR202603260005');

        $this->assertSame(SyncDocumentStatus::Pulled, $document->status);
        $this->assertSame(SyncDocumentType::PurchaseRequest, $document->document_type);
        $this->assertSame('default', $document->source_connection);
        $this->assertSame('db2', $document->target_connection);
        $this->assertSame('2026-03-26', $document->source_date?->toDateString());
        $this->assertSame(3, $document->source_branch_id);
        $this->assertSame('Outlet Senopati', $document->source_branch_name);
        $this->assertSame(2, $document->source_status_id);
        $this->assertSame('Authorized', $document->source_status_name);
        $this->assertSame('PR202603260005', $document->payload['number']);
        $this->assertSame(24.0, (float) $document->payload['lines'][0]['qty']);
        $this->assertSame(64, strlen($document->payload_hash));
        $this->assertNotNull($document->pulled_at);
        $this->assertSame($run->id, $document->sync_run_id);

        $event = SyncDocumentEvent::query()->sole();
        $this->assertSame('pulled', $event->event);
        $this->assertSame(SyncDocumentStatus::Pulled->value, $event->to_status);
        $this->assertSame($actor->id, $event->user_id);
        $this->assertSame($run->id, $event->sync_run_id);

        $this->assertSame(SyncRunStatus::Finished, $run->status);
        $this->assertSame(1, $run->counts['new']);
        $this->assertNotNull($run->finished_at);
    }

    #[Test]
    public function every_list_page_is_read(): void
    {
        foreach (range(1, 150) as $i) {
            $this->givenDocument(sprintf('PR2026032600%03d', $i));
        }

        $run = $this->pull();

        $this->assertSame(150, SyncDocument::query()->count());
        $this->assertSame(150, $run->counts['new']);
    }

    #[Test]
    public function the_list_is_asked_for_the_filtered_period(): void
    {
        $this->givenDocument('PR202603260005');

        $this->pull();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), CorePurchaseRequest::PATH.'?')
            && str_contains($request->url(), 'purchaseRequestDateFrom=2026-03-01')
            && str_contains($request->url(), 'purchaseRequestDateTo=2026-03-31'));
    }

    #[Test]
    public function the_same_document_for_another_target_is_a_separate_row(): void
    {
        EsbConnection::query()->create([
            'connection' => 'db3',
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => 'https://esb.example.test/db3-core',
            'is_active' => true,
        ]);
        $this->givenDocument('PR202603260005');

        $this->pull(target: 'db2');
        $this->pull(target: 'db3');

        $this->assertSame(['db2', 'db3'], SyncDocument::query()->orderBy('target_connection')->pluck('target_connection')->all());
    }

    // ---------------------------------------------------------- re-pulling

    #[Test]
    public function an_unchanged_document_is_left_alone(): void
    {
        $this->givenDocument('PR202603260005');
        $this->pull();
        $before = $this->document('PR202603260005');

        $run = $this->pull();

        $after = $this->document('PR202603260005');
        $this->assertSame($before->payload_hash, $after->payload_hash);
        $this->assertSame(1, SyncDocumentEvent::query()->count());
        $this->assertSame(1, $run->counts['unchanged']);
    }

    #[Test]
    public function a_change_only_in_stock_figures_and_linked_documents_is_not_a_change(): void
    {
        $this->givenDocument('PR202603260005');
        $this->pull();
        $hash = $this->document('PR202603260005')->payload_hash;

        // Stock, suggestions and the documents raised from this request move
        // every day. None of them is sent to the target, so none of them
        // makes the copy stale.
        $this->givenDocument(
            'PR202603260005',
            ['purchaseNums' => ['PO202603270001'], 'editedDate' => '2026-03-27 08:00:00'],
            ['stock' => 99, 'suggestionQty' => 1, 'maxBranchProductQty' => 70],
        );

        $run = $this->pull();

        $this->assertSame($hash, $this->document('PR202603260005')->payload_hash);
        $this->assertSame(1, $run->counts['unchanged']);
    }

    #[Test]
    public function a_status_change_alone_refreshes_the_source_status_without_an_event(): void
    {
        $this->givenDocument('PR202603260005');
        $this->pull();

        $this->givenDocument('PR202603260005', ['statusID' => 5, 'statusName' => 'Closed']);
        $this->pull();

        $document = $this->document('PR202603260005');
        $this->assertSame(5, $document->source_status_id);
        $this->assertSame('Closed', $document->source_status_name);
        $this->assertSame(1, SyncDocumentEvent::query()->count());
    }

    #[Test]
    public function a_changed_document_not_yet_sent_is_replaced_and_pulled_again(): void
    {
        foreach ([SyncDocumentStatus::Pulled, SyncDocumentStatus::Ready, SyncDocumentStatus::Blocked, SyncDocumentStatus::Failed] as $status) {
            SyncDocument::query()->delete();
            $this->givenDocument('PR202603260005');
            $this->pull();
            $this->document('PR202603260005')->update([
                'status' => $status,
                'resolved_payload' => ['anything' => true],
                'block_reasons' => ['Some reason'],
                'last_error' => 'Some error',
            ]);

            $this->givenDocument('PR202603260005', [], ['qty' => 30]);
            $run = $this->pull();

            $document = $this->document('PR202603260005');
            $this->assertSame(SyncDocumentStatus::Pulled, $document->status, $status->value);
            $this->assertSame(30.0, (float) $document->payload['lines'][0]['qty']);
            $this->assertNull($document->resolved_payload);
            $this->assertNull($document->block_reasons);
            $this->assertNull($document->last_error);
            $this->assertSame(1, $run->counts['repulled']);
            $this->assertSame('repulled', SyncDocumentEvent::query()->latest('id')->first()?->event);
        }
    }

    #[Test]
    public function a_changed_document_already_sent_keeps_the_copy_that_was_sent(): void
    {
        foreach ([SyncDocumentStatus::Synced, SyncDocumentStatus::Approved] as $status) {
            SyncDocument::query()->delete();
            $this->givenDocument('PR202603260005');
            $this->pull();
            $original = $this->document('PR202603260005');
            $original->update(['status' => $status, 'target_number' => 'PR-DB2-0001']);

            $this->givenDocument('PR202603260005', [], ['qty' => 30]);
            $run = $this->pull();

            $document = $this->document('PR202603260005');
            $this->assertSame(SyncDocumentStatus::ChangedAtSource, $document->status, $status->value);
            // The stored payload is the evidence of what DB 2 received.
            $this->assertSame($original->payload_hash, $document->payload_hash);
            $this->assertSame(24.0, (float) $document->payload['lines'][0]['qty']);
            $this->assertNotSame($original->payload_hash, $document->latest_source_hash);
            $this->assertSame(1, $run->counts['source_changed']);

            $event = SyncDocumentEvent::query()->latest('id')->first();
            $this->assertSame('source_changed', $event?->event);
            $this->assertSame(30.0, (float) $event->context['payload']['lines'][0]['qty']);
        }
    }

    #[Test]
    public function a_changed_document_in_an_unsettled_send_keeps_its_status(): void
    {
        foreach ([SyncDocumentStatus::Sending, SyncDocumentStatus::Unconfirmed] as $status) {
            SyncDocument::query()->delete();
            $this->givenDocument('PR202603260005');
            $this->pull();
            $original = $this->document('PR202603260005');
            $original->update(['status' => $status]);

            $this->givenDocument('PR202603260005', [], ['qty' => 30]);
            $this->pull();

            $document = $this->document('PR202603260005');
            // It may already be in DB 2. Only an operator can settle that,
            // so the pull records what changed and leaves the rest alone.
            $this->assertSame($status, $document->status, $status->value);
            $this->assertSame($original->payload_hash, $document->payload_hash);
            $this->assertSame('source_changed', SyncDocumentEvent::query()->latest('id')->first()?->event);
        }
    }

    #[Test]
    public function the_same_source_change_is_recorded_once(): void
    {
        $this->givenDocument('PR202603260005');
        $this->pull();
        $this->document('PR202603260005')->update(['status' => SyncDocumentStatus::Synced]);

        $this->givenDocument('PR202603260005', [], ['qty' => 30]);
        $this->pull();
        $run = $this->pull();

        $this->assertSame(1, SyncDocumentEvent::query()->where('event', 'source_changed')->count());
        $this->assertSame(1, $run->counts['unchanged']);
    }

    // ----------------------------------------------------------- stopping

    #[Test]
    public function an_esb_failure_stops_the_run_and_keeps_what_was_pulled(): void
    {
        $this->givenDocument('PR202603260001');
        $this->givenDocument('PR202603260002');
        $this->failOnDetail = 'PR202603260002';

        $run = $this->pull();

        $this->assertSame(SyncRunStatus::Stopped, $run->status);
        $this->assertNotNull($run->stopped_reason);
        $this->assertNotNull($run->finished_at);
        $this->assertSame(['PR202603260001'], SyncDocument::query()->pluck('source_number')->all());
    }

    #[Test]
    public function too_many_documents_stop_the_run_before_any_detail_is_read(): void
    {
        foreach (range(1, PullSyncDocuments::MAX_DOCUMENTS + 1) as $i) {
            $this->rows[] = CorePurchaseRequest::row(sprintf('PR20260326%05d', $i));
        }

        $run = $this->pull();

        $this->assertSame(SyncRunStatus::Stopped, $run->status);
        $this->assertStringContainsString('narrow', strtolower((string) $run->stopped_reason));
        $this->assertSame(0, SyncDocument::query()->count());
        Http::assertSentCount(1);
    }

    #[Test]
    public function only_the_source_connection_is_called(): void
    {
        $this->givenDocument('PR202603260005');

        $this->pull();

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer token-db1'));
        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), self::TARGET_HOST));
    }

    #[Test]
    public function a_run_that_is_not_running_is_not_pulled_again(): void
    {
        $this->givenDocument('PR202603260005');

        $run = SyncRun::query()->create([
            'step' => SyncStep::Pull,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'filters' => ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_ids' => []],
            'status' => SyncRunStatus::Finished,
            'started_at' => now(),
        ]);

        (new PullSyncDocumentsJob($run->id))->handle(app(PullSyncDocuments::class), app(StartSyncRun::class));

        Http::assertNothingSent();
        $this->assertSame(0, SyncDocument::query()->count());
    }

    #[Test]
    public function a_job_that_dies_marks_its_run_stopped(): void
    {
        $run = SyncRun::query()->create([
            'step' => SyncStep::Pull,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'filters' => ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_ids' => []],
            'status' => SyncRunStatus::Running,
            'started_at' => now(),
        ]);

        (new PullSyncDocumentsJob($run->id))->failed(new RuntimeException('worker died'));

        $run->refresh();
        $this->assertSame(SyncRunStatus::Stopped, $run->status);
        $this->assertNotNull($run->stopped_reason);
    }

    // -------------------------------------------------------------- events

    #[Test]
    public function an_event_cannot_be_changed_or_deleted(): void
    {
        $this->givenDocument('PR202603260005');
        $this->pull();

        $event = SyncDocumentEvent::query()->sole();

        try {
            $event->update(['event' => 'tampered']);
            $this->fail('An event must not be updatable.');
        } catch (RuntimeException) {
        }

        $this->expectException(RuntimeException::class);
        $event->delete();
    }
}
