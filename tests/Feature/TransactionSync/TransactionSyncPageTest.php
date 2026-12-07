<?php

namespace Tests\Feature\TransactionSync;

use App\Authorization\Role;
use App\Jobs\PullSyncDocuments;
use App\Jobs\ValidateSyncDocuments;
use App\Models\AuditLog;
use App\Models\SyncDocument;
use App\Models\SyncDocumentEvent;
use App\Models\SyncRun;
use App\Models\User;
use App\Sync\SyncDocumentStatus;
use App\Sync\SyncDocumentType;
use App\Sync\SyncRunStatus;
use App\Sync\SyncStep;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The transaction sync screen (TODO-sync-transaksi.md Phase 2).
 *
 * Phase 2 reads from the source connection only. Nothing on this screen
 * writes to an ESB yet, and the stored copies are read-only.
 */
class TransactionSyncPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        config()->set('esb.environment', 'staging_int');
    }

    private function userWithRole(Role $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    private function admin(): User
    {
        return $this->userWithRole(Role::SuperAdmin);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function pullPayload(array $overrides = []): array
    {
        return array_merge([
            'document_type' => 'purchase-request',
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'date_from' => '2026-03-01',
            'date_to' => '2026-03-31',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function storedDocument(array $overrides = []): SyncDocument
    {
        return SyncDocument::query()->create(array_merge([
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'source_number' => 'PR202603260005',
            'source_date' => '2026-03-26',
            'source_branch_id' => 3,
            'source_branch_name' => 'Outlet Senopati',
            'source_status_id' => 2,
            'source_status_name' => 'Authorized',
            'payload' => ['number' => 'PR202603260005', 'notes' => 'Restock bar', 'lines' => [['productCode' => 'Air_mineral', 'qty' => 24]]],
            'payload_hash' => str_repeat('a', 64),
            'status' => SyncDocumentStatus::Pulled,
            'pulled_at' => now(),
        ], $overrides));
    }

    // -------------------------------------------------------------- access

    #[Test]
    public function guests_are_redirected_to_login(): void
    {
        $this->get(route('transaction-sync.index'))->assertRedirect(route('login'));
    }

    #[Test]
    public function only_a_user_with_the_view_permission_sees_the_screen(): void
    {
        foreach ([Role::ItAdmin, Role::IntegrationOperator, Role::Viewer] as $role) {
            $this->actingAs($this->userWithRole($role))
                ->get(route('transaction-sync.index'))
                ->assertForbidden();
        }

        $this->actingAs($this->admin())
            ->get(route('transaction-sync.index'))
            ->assertOk();
    }

    #[Test]
    public function only_a_user_with_the_run_permission_may_pull(): void
    {
        Queue::fake();

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->post(route('transaction-sync.pull'), $this->pullPayload())
            ->assertForbidden();

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('sync_runs', 0);
    }

    // --------------------------------------------------------------- index

    #[Test]
    public function the_screen_lists_stored_documents_runs_and_counts(): void
    {
        $this->storedDocument();
        $this->storedDocument(['source_number' => 'PR202603260006', 'status' => SyncDocumentStatus::Synced, 'target_number' => 'PR-DB2-1']);
        SyncRun::query()->create([
            'step' => SyncStep::Pull,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'filters' => ['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_ids' => []],
            'status' => SyncRunStatus::Finished,
            'counts' => ['new' => 2],
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        $this->actingAs($this->admin())
            ->get(route('transaction-sync.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('transaction-sync/index')
                ->has('documents.data', 2)
                ->where('documents.data.0.sourceNumber', 'PR202603260006')
                ->where('documents.data.0.targetNumber', 'PR-DB2-1')
                ->where('counts.pulled', 1)
                ->where('counts.synced', 1)
                ->has('runs', 1)
                ->where('runs.0.counts.new', 2)
                ->where('busy', false)
                ->where('documentTypes.0.value', 'purchase-request')
                ->where('connectionNames', ['default']),
            );
    }

    #[Test]
    public function the_document_list_can_be_filtered_by_status(): void
    {
        $this->storedDocument();
        $this->storedDocument(['source_number' => 'PR202603260006', 'status' => SyncDocumentStatus::Blocked]);

        $this->actingAs($this->admin())
            ->get(route('transaction-sync.index', ['status' => 'blocked']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('documents.data', 1)
                ->where('documents.data.0.sourceNumber', 'PR202603260006')
                ->where('filters.status', 'blocked'),
            );
    }

    #[Test]
    public function the_screen_does_not_call_the_esb(): void
    {
        Http::fake();
        $this->storedDocument();

        $this->actingAs($this->admin())->get(route('transaction-sync.index'))->assertOk();

        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------- pull

    #[Test]
    public function a_pull_creates_a_running_run_queues_it_and_is_audited(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('transaction-sync.pull'), $this->pullPayload(['branch_ids' => [3, 4]]))
            ->assertRedirect(route('transaction-sync.index'));

        $run = SyncRun::query()->sole();

        $this->assertSame(SyncStep::Pull, $run->step);
        $this->assertSame(SyncRunStatus::Running, $run->status);
        $this->assertSame(SyncDocumentType::PurchaseRequest, $run->document_type);
        $this->assertSame('default', $run->source_connection);
        $this->assertSame('db2', $run->target_connection);
        $this->assertSame(['date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'branch_ids' => [3, 4]], $run->filters);
        $this->assertSame($admin->id, $run->user_id);

        Queue::assertPushed(PullSyncDocuments::class, fn (PullSyncDocuments $job): bool => $job->runId === $run->id);

        $audit = AuditLog::query()->sole();
        $this->assertSame('transaction-sync.pull-requested', $audit->action);
        $this->assertSame('db2', $audit->metadata['target_connection']);
    }

    #[Test]
    public function a_second_pull_for_the_same_pair_is_refused_while_one_runs(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('transaction-sync.pull'), $this->pullPayload());
        $this->actingAs($admin)->post(route('transaction-sync.pull'), $this->pullPayload(['date_from' => '2026-03-10']));

        $this->assertDatabaseCount('sync_runs', 1);
        Queue::assertPushed(PullSyncDocuments::class, 1);
    }

    #[Test]
    public function a_pull_is_validated(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $cases = [
            'document_type' => ['document_type' => 'purchase-order'],
            'date_from' => ['date_from' => null],
            'date_to' => ['date_to' => '2026-02-01'],
            'source_connection' => ['source_connection' => 'DB 1'],
            'target_connection' => ['target_connection' => 'default'],
            'branch_ids.0' => ['branch_ids' => ['x']],
        ];

        foreach ($cases as $field => $override) {
            $this->actingAs($admin)
                ->post(route('transaction-sync.pull'), $this->pullPayload($override))
                ->assertSessionHasErrors($field);
        }

        // A period longer than the gateway's own ceiling keeps one pull to a
        // bounded number of ESB reads.
        $this->actingAs($admin)
            ->post(route('transaction-sync.pull'), $this->pullPayload(['date_to' => '2026-05-15']))
            ->assertSessionHasErrors('date_to');

        $this->assertDatabaseCount('sync_runs', 0);
        Queue::assertNothingPushed();
    }

    // ------------------------------------------------------------ validate

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function validatePayload(array $overrides = []): array
    {
        return array_merge([
            'document_type' => 'purchase-request',
            'source_connection' => 'default',
            'target_connection' => 'db2',
        ], $overrides);
    }

    #[Test]
    public function only_a_user_with_the_run_permission_may_validate(): void
    {
        Queue::fake();

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->post(route('transaction-sync.validate'), $this->validatePayload())
            ->assertForbidden();

        $this->assertDatabaseCount('sync_runs', 0);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function validate_again_queues_a_validation_run_and_is_audited(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('transaction-sync.validate'), $this->validatePayload(['refresh_mapping' => true]))
            ->assertRedirect(route('transaction-sync.index'));

        $run = SyncRun::query()->sole();
        $this->assertSame(SyncStep::Validate, $run->step);
        $this->assertSame(SyncRunStatus::Running, $run->status);
        $this->assertSame(['refresh_mapping' => true], $run->filters);
        $this->assertSame($admin->id, $run->user_id);

        Queue::assertPushed(ValidateSyncDocuments::class, fn (ValidateSyncDocuments $job): bool => $job->runId === $run->id);

        $audit = AuditLog::query()->sole();
        $this->assertSame('transaction-sync.validate-requested', $audit->action);
        $this->assertTrue($audit->metadata['filters']['refresh_mapping']);
    }

    #[Test]
    public function reload_mapping_is_off_unless_asked_for(): void
    {
        Queue::fake();

        $this->actingAs($this->admin())->post(route('transaction-sync.validate'), $this->validatePayload());

        $this->assertSame(['refresh_mapping' => false], SyncRun::query()->sole()->filters);
    }

    #[Test]
    public function a_validation_waits_for_a_pull_of_the_same_pair(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('transaction-sync.pull'), $this->pullPayload());
        $this->actingAs($admin)->post(route('transaction-sync.validate'), $this->validatePayload());

        $this->assertDatabaseCount('sync_runs', 1);
        Queue::assertNotPushed(ValidateSyncDocuments::class);
    }

    #[Test]
    public function a_validation_request_is_validated(): void
    {
        Queue::fake();
        $admin = $this->admin();

        foreach ([
            'document_type' => ['document_type' => 'purchase-order'],
            'source_connection' => ['source_connection' => 'DB 1'],
            'target_connection' => ['target_connection' => 'default'],
            'refresh_mapping' => ['refresh_mapping' => 'maybe'],
        ] as $field => $override) {
            $this->actingAs($admin)
                ->post(route('transaction-sync.validate'), $this->validatePayload($override))
                ->assertSessionHasErrors($field);
        }

        $this->assertDatabaseCount('sync_runs', 0);
    }

    // ---------------------------------------------------------------- show

    #[Test]
    public function a_document_shows_its_read_only_payload_and_history(): void
    {
        $document = $this->storedDocument();
        SyncDocumentEvent::query()->create([
            'sync_document_id' => $document->id,
            'event' => 'pulled',
            'to_status' => 'pulled',
            'context' => [],
        ]);

        $this->actingAs($this->admin())
            ->get(route('transaction-sync.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('transaction-sync/show')
                ->where('document.sourceNumber', 'PR202603260005')
                ->where('document.payload.notes', 'Restock bar')
                ->where('document.status', 'pulled')
                ->where('document.resolvedPayload', null)
                ->has('events', 1)
                ->where('events.0.event', 'pulled'),
            );
    }

    #[Test]
    public function a_stored_copy_cannot_be_edited_through_the_screen(): void
    {
        $document = $this->storedDocument();

        $this->actingAs($this->admin())
            ->put('/transaction-sync/documents/'.$document->id, ['payload' => ['notes' => 'changed']])
            ->assertMethodNotAllowed();

        $this->assertSame('Restock bar', $document->fresh()?->payload['notes']);
    }

    #[Test]
    public function a_ready_document_shows_what_would_be_sent(): void
    {
        $document = $this->storedDocument([
            'status' => SyncDocumentStatus::Ready,
            'resolved_payload' => ['branchId' => 30, 'notes' => 'Restock bar [SYNC default: PR202603260005]', 'lines' => [['productDetailId' => 9010, 'requestProcessId' => 11, 'qty' => 24, 'notes' => null]]],
            'validated_at' => now(),
        ]);

        $this->actingAs($this->admin())
            ->get(route('transaction-sync.show', $document))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('document.status', 'ready')
                ->where('document.resolvedPayload.branchId', 30)
                ->where('document.resolvedPayload.lines.0.productDetailId', 9010),
            );
    }
}
