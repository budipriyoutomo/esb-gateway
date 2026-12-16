<?php

namespace Tests\Feature\TransactionSync;

use App\Authorization\Permission;
use App\Authorization\Role;
use App\Jobs\PullSyncDocuments;
use App\Jobs\PushSyncDocuments;
use App\Jobs\ValidateSyncDocuments;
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
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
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
    public function the_document_list_its_counts_and_runs_can_be_filtered_by_type(): void
    {
        $this->storedDocument(['status' => SyncDocumentStatus::Blocked]);
        $this->storedDocument([
            'document_type' => SyncDocumentType::PurchaseOrder,
            'source_number' => 'PO202603260001',
            'status' => SyncDocumentStatus::Blocked,
        ]);
        $this->storedDocument([
            'document_type' => SyncDocumentType::PurchaseOrder,
            'source_number' => 'PO202603260002',
            'status' => SyncDocumentStatus::Ready,
        ]);
        SyncRun::query()->create([
            'step' => SyncStep::Pull,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'filters' => [],
            'status' => SyncRunStatus::Finished,
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        $this->actingAs($this->admin())
            ->get(route('transaction-sync.index', ['type' => 'purchase-order', 'status' => 'blocked']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('documents.data', 1)
                ->where('documents.data.0.sourceNumber', 'PO202603260001')
                ->where('counts.blocked', 1)
                ->where('counts.ready', 1)
                ->has('runs', 0)
                ->where('filters', ['status' => 'blocked', 'type' => 'purchase-order']),
            );
    }

    #[Test]
    public function a_run_of_another_type_still_holds_the_pull_form(): void
    {
        SyncRun::query()->create([
            'step' => SyncStep::Pull,
            'document_type' => SyncDocumentType::PurchaseRequest,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'filters' => [],
            'status' => SyncRunStatus::Running,
            'started_at' => now(),
        ]);

        $this->actingAs($this->admin())
            ->get(route('transaction-sync.index', ['type' => 'purchase-order']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('runs', 0)
                ->where('busy', true),
            );
    }

    #[Test]
    public function an_unknown_type_filter_shows_every_type(): void
    {
        $this->storedDocument();
        $this->storedDocument(['document_type' => SyncDocumentType::PurchaseOrder, 'source_number' => 'PO202603260001']);

        $this->actingAs($this->admin())
            ->get(route('transaction-sync.index', ['type' => 'nope']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('documents.data', 2)
                ->where('filters.type', null),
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

    // ----------------------------------------------------- source branches

    private const DB2_HOST = 'https://esb.example.test/db2-core';

    /**
     * A db2 connection with its own token, and an ESB that answers GET
     * /branch per host. Anything else is a failure of the test.
     *
     * @param  int  $db2Status  HTTP status db2 answers with
     */
    private function fakeBranches(int $db2Status = 200): void
    {
        config()->set('esb.auth.mechanism', 'static_token');
        config()->set('esb.auth.static_token', 'token-db1');
        config()->set('esb.retry.base_delay_ms', 0);
        config()->set('esb.retry.max_attempts', 1);

        EsbConnection::query()->create([
            'connection' => 'db2',
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => self::DB2_HOST,
            'auth_mechanism' => 'static_token',
            'credentials' => ['static_token' => 'token-db2'],
            'is_active' => true,
        ]);

        Http::fake(function (Request $request) use ($db2Status) {
            if ($request->method() !== 'GET' || ! str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/branch')) {
                throw new RuntimeException('Unexpected request: '.$request->method().' '.$request->url());
            }

            if (str_starts_with($request->url(), self::DB2_HOST)) {
                if ($db2Status !== 200) {
                    return Http::response(['code' => 'EC03100099', 'message' => 'Internal error', 'status' => 'fail', 'result' => null], $db2Status);
                }

                $branches = [
                    ['branchID' => 31, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG'],
                    ['branchID' => 30, 'branchName' => 'Outlet Bintaro', 'branchCode' => 'BTR'],
                ];
            } else {
                $branches = [['branchID' => 3, 'branchName' => 'Outlet Senopati', 'branchCode' => 'SNP']];
            }

            return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $branches, 'errors' => null]);
        });
    }

    #[Test]
    public function each_document_type_says_whether_a_pull_can_be_narrowed_to_branches(): void
    {
        $this->actingAs($this->admin())
            ->get(route('transaction-sync.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('documentTypes', fn ($types): bool => collect($types)->every(
                    fn (array $type): bool => is_bool($type['filtersByBranch'] ?? null),
                ) && collect($types)->firstWhere('value', 'purchase-request')['filtersByBranch'] === true
                    && collect($types)->firstWhere('value', 'memorial-journal')['filtersByBranch'] === false),
            );
    }

    #[Test]
    public function the_source_branches_are_read_only_when_the_form_asks_for_them(): void
    {
        $this->fakeBranches();

        $this->actingAs($this->admin())
            ->get(route('transaction-sync.index', ['branches_from' => 'db2']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('sourceBranches')
                ->reloadOnly('sourceBranches', fn (AssertableInertia $reload) => $reload
                    ->where('sourceBranches.connection', 'db2')
                    ->where('sourceBranches.error', null)
                    // Sorted by name, for a picker.
                    ->where('sourceBranches.branches', [
                        ['id' => 30, 'name' => 'Outlet Bintaro', 'code' => 'BTR'],
                        ['id' => 31, 'name' => 'Outlet Kemang', 'code' => 'KMG'],
                    ]),
                ),
            );

        // Read from db2, with db2's own token, and nothing else.
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::DB2_HOST)
            && str_contains(implode(' ', $request->header('Authorization')), 'token-db2'));
    }

    #[Test]
    public function the_default_connection_still_reads_its_own_branches(): void
    {
        $this->fakeBranches();

        $this->actingAs($this->admin())
            ->get(route('transaction-sync.index', ['branches_from' => 'default']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->reloadOnly('sourceBranches', fn (AssertableInertia $reload) => $reload
                    ->where('sourceBranches.connection', 'default')
                    ->where('sourceBranches.branches', [['id' => 3, 'name' => 'Outlet Senopati', 'code' => 'SNP']]),
                ),
            );

        Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), self::DB2_HOST));
        Http::assertSent(fn (Request $request): bool => str_contains(implode(' ', $request->header('Authorization')), 'token-db1'));
    }

    #[Test]
    public function an_unknown_connection_has_no_branches_and_calls_no_esb(): void
    {
        $this->fakeBranches();

        foreach (['db9', 'Not a name!', ''] as $name) {
            $this->actingAs($this->admin())
                ->get(route('transaction-sync.index', ['branches_from' => $name]))
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->reloadOnly('sourceBranches', fn (AssertableInertia $reload) => $reload
                        ->where('sourceBranches.branches', [])
                        ->where('sourceBranches.error', fn (?string $error): bool => is_string($error) && str_contains($error, 'not set up')),
                    ),
                );
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function an_esb_failure_while_reading_branches_is_shown_not_thrown(): void
    {
        $this->fakeBranches(db2Status: 500);

        $this->actingAs($this->admin())
            ->get(route('transaction-sync.index', ['branches_from' => 'db2']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->reloadOnly('sourceBranches', fn (AssertableInertia $reload) => $reload
                    ->where('sourceBranches.connection', 'db2')
                    ->where('sourceBranches.branches', [])
                    ->where('sourceBranches.error', fn (?string $error): bool => is_string($error)
                        && str_contains($error, 'reference:')
                        && ! str_contains($error, 'token-db2')
                        && ! str_contains($error, 'Internal error')),
                ),
            );
    }

    #[Test]
    public function only_a_user_who_may_pull_can_read_the_source_branches(): void
    {
        $this->fakeBranches();
        $viewer = User::factory()->create();
        $viewer->givePermissionTo(Permission::ViewTransactionSync->value);

        $this->actingAs($viewer)
            ->get(route('transaction-sync.index', ['branches_from' => 'db2']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canRun', false)
                ->reloadOnly('sourceBranches', fn (AssertableInertia $reload) => $reload
                    ->where('sourceBranches', null),
                ),
            );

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
            'document_type' => ['document_type' => 'sales-invoice'],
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
            'document_type' => ['document_type' => 'sales-invoice'],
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

    // ---------------------------------------------------------------- push

    #[Test]
    public function only_a_user_with_the_run_permission_may_push(): void
    {
        Queue::fake();

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->post(route('transaction-sync.push'), $this->validatePayload())
            ->assertForbidden();

        $this->assertDatabaseCount('sync_runs', 0);
    }

    #[Test]
    public function a_push_queues_a_run_and_is_audited(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('transaction-sync.push'), $this->validatePayload())
            ->assertRedirect(route('transaction-sync.index'));

        $run = SyncRun::query()->sole();
        $this->assertSame(SyncStep::Push, $run->step);
        $this->assertSame($admin->id, $run->user_id);
        Queue::assertPushed(PushSyncDocuments::class, fn (PushSyncDocuments $job): bool => $job->runId === $run->id);
        $this->assertSame('transaction-sync.push-requested', AuditLog::query()->sole()->action);
    }

    #[Test]
    public function a_push_waits_for_any_other_run_of_the_pair(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('transaction-sync.validate'), $this->validatePayload());
        $this->actingAs($admin)->post(route('transaction-sync.push'), $this->validatePayload());

        $this->assertDatabaseCount('sync_runs', 1);
        Queue::assertNotPushed(PushSyncDocuments::class);
    }

    #[Test]
    public function the_screen_names_the_environment_a_push_writes_to(): void
    {
        $this->actingAs($this->admin())
            ->get(route('transaction-sync.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('environment', 'staging_int'));
    }

    // ------------------------------------------------- settling unconfirmed

    #[Test]
    public function an_unconfirmed_document_found_on_the_target_is_marked_sent_with_its_number(): void
    {
        $admin = $this->admin();
        $document = $this->storedDocument(['status' => SyncDocumentStatus::Unconfirmed, 'last_error' => 'No clear answer']);

        $this->actingAs($admin)
            ->post(route('transaction-sync.mark-sent', $document), ['target_number' => 'PRDB20009'])
            ->assertRedirect(route('transaction-sync.show', $document));

        $document->refresh();
        $this->assertSame(SyncDocumentStatus::Synced, $document->status);
        $this->assertSame('PRDB20009', $document->target_number);
        $this->assertNotNull($document->sent_at);
        $this->assertNull($document->last_error);

        $event = SyncDocumentEvent::query()->where('sync_document_id', $document->id)->sole();
        $this->assertSame(['marked_sent', 'unconfirmed', 'synced', $admin->id], [$event->event, $event->from_status, $event->to_status, $event->user_id]);

        $audit = AuditLog::query()->sole();
        $this->assertSame('transaction-sync.document-marked', $audit->action);
        $this->assertSame('sent', $audit->metadata['outcome']);
        $this->assertSame('PRDB20009', $audit->metadata['target_number']);
    }

    #[Test]
    public function an_unconfirmed_document_not_on_the_target_goes_back_to_ready(): void
    {
        $document = $this->storedDocument([
            'status' => SyncDocumentStatus::Unconfirmed,
            'resolved_payload' => ['branchId' => 30],
            'validated_hash' => str_repeat('a', 64),
        ]);

        $this->actingAs($this->admin())
            ->post(route('transaction-sync.mark-not-sent', $document))
            ->assertRedirect(route('transaction-sync.show', $document));

        $this->assertSame(SyncDocumentStatus::Ready, $document->refresh()->status);
        $this->assertSame('not_sent', AuditLog::query()->sole()->metadata['outcome']);
    }

    #[Test]
    public function an_unconfirmed_document_whose_draft_is_stale_goes_back_to_pulled(): void
    {
        $document = $this->storedDocument([
            'status' => SyncDocumentStatus::Unconfirmed,
            'resolved_payload' => ['branchId' => 30],
            'validated_hash' => str_repeat('b', 64),
        ]);

        $this->actingAs($this->admin())->post(route('transaction-sync.mark-not-sent', $document));

        $document->refresh();
        $this->assertSame(SyncDocumentStatus::Pulled, $document->status);
        $this->assertNull($document->resolved_payload);
    }

    #[Test]
    public function only_an_unconfirmed_document_can_be_settled_by_hand(): void
    {
        $admin = $this->admin();
        $document = $this->storedDocument(['status' => SyncDocumentStatus::Ready]);

        $this->actingAs($admin)
            ->post(route('transaction-sync.mark-sent', $document), ['target_number' => 'PRDB20009'])
            ->assertSessionHasErrors('document');
        $this->actingAs($admin)
            ->post(route('transaction-sync.mark-not-sent', $document))
            ->assertSessionHasErrors('document');

        $this->assertSame(SyncDocumentStatus::Ready, $document->refresh()->status);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    #[Test]
    public function settling_by_hand_needs_the_run_permission_and_a_plain_document_number(): void
    {
        $document = $this->storedDocument(['status' => SyncDocumentStatus::Unconfirmed]);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->post(route('transaction-sync.mark-not-sent', $document))
            ->assertForbidden();

        foreach (['', '../evil', str_repeat('x', 65)] as $number) {
            $this->actingAs($this->admin())
                ->post(route('transaction-sync.mark-sent', $document), ['target_number' => $number])
                ->assertSessionHasErrors('target_number');
        }

        $this->assertSame(SyncDocumentStatus::Unconfirmed, $document->refresh()->status);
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
