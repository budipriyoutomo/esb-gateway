<?php

namespace Tests\Feature\MasterSync;

use App\Audit\AuditAction;
use App\Authorization\Permission;
use App\Authorization\Role;
use App\Jobs\CompareSyncMasters;
use App\Jobs\PullSyncMasters;
use App\Models\AuditLog;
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
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The master sync screens (ADR-036, TODO-master-sync.md Phases M2–M3).
 *
 * Pull and compare are queued and only read. A record's page explains each
 * action it offers; sending writes that one record with the chosen action.
 */
class MasterSyncPageTest extends TestCase
{
    use RefreshDatabase;

    private const TARGET_HOST = 'https://esb.example.test/db2-core';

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
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::SuperAdmin->value);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function storedRecord(array $overrides = []): SyncMasterRecord
    {
        return SyncMasterRecord::query()->create(array_merge([
            'master_type' => SyncMasterType::SupplierCategory,
            'source_connection' => 'default',
            'target_connection' => 'db2',
            'source_key' => 'sayur segar',
            'source_id' => 3,
            'source_label' => 'Sayur Segar',
            'payload' => ['id' => 3, 'name' => 'Sayur Segar', 'active' => true],
            'payload_hash' => str_repeat('a', 64),
            'status' => SyncMasterStatus::Pulled,
            'pulled_at' => now(),
        ], $overrides));
    }

    /**
     * @return array<string, string>
     */
    private function pair(): array
    {
        return ['master_type' => 'supplier-category', 'source_connection' => 'default', 'target_connection' => 'db2'];
    }

    #[Test]
    public function guests_are_redirected_to_login(): void
    {
        $this->get(route('master-sync.index'))->assertRedirect(route('login'));
    }

    #[Test]
    public function only_a_user_with_the_view_permission_sees_the_screen(): void
    {
        foreach ([Role::ItAdmin, Role::IntegrationOperator, Role::Viewer] as $role) {
            $user = User::factory()->create();
            $user->assignRole($role->value);

            $this->actingAs($user)->get(route('master-sync.index'))->assertForbidden();
        }

        $viewer = User::factory()->create();
        $viewer->givePermissionTo(Permission::ViewMasterSync->value);

        $this->actingAs($viewer)->get(route('master-sync.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canRun', false));

        $this->actingAs($viewer)->post(route('master-sync.pull'), $this->pair())->assertForbidden();
    }

    #[Test]
    public function the_screen_lists_records_of_one_type_with_counts_per_comparison(): void
    {
        $this->storedRecord(['comparison' => SyncMasterComparison::Different, 'status' => SyncMasterStatus::Compared, 'target_id' => 30, 'differences' => [['field' => 'name', 'label' => 'Name', 'target' => 'sayur segar', 'source' => 'Sayur Segar']], 'compared_hash' => str_repeat('b', 64)]);
        $this->storedRecord(['source_key' => 'minuman', 'source_label' => 'Minuman']);

        $this->actingAs($this->admin())->get(route('master-sync.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('master-sync/index')
                ->where('filters.type', 'supplier-category')
                ->where('counts.different', 1)
                ->where('counts.pending', 1)
                ->where('counts.new', 0)
                ->has('records.data', 2)
                ->where('records.data.1.sourceLabel', 'Sayur Segar')
                ->where('records.data.1.comparison', 'different')
                ->where('records.data.1.differenceCount', 1)
                ->where('records.data.1.actions', ['update', 'create'])
                ->where('masterTypes.0.value', 'supplier-category')
                ->where('canRun', true));

        $this->actingAs($this->admin())->get(route('master-sync.index', ['comparison' => 'different']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('records.data', 1));
    }

    #[Test]
    public function pull_queues_a_run_and_records_who_asked(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('master-sync.pull'), $this->pair())
            ->assertRedirect(route('master-sync.index', ['type' => 'supplier-category']));

        $run = SyncMasterRun::query()->sole();
        $this->assertSame(SyncMasterStep::Pull, $run->step);
        $this->assertSame($admin->id, $run->user_id);
        Queue::assertPushed(PullSyncMasters::class, fn (PullSyncMasters $job): bool => $job->runId === $run->id);
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::MasterSyncPullRequested->value)->where('actor_id', $admin->id)->exists());
    }

    #[Test]
    public function compare_queues_a_run_and_a_second_request_waits(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('master-sync.compare'), $this->pair())->assertRedirect();
        $this->actingAs($admin)->post(route('master-sync.compare'), $this->pair())->assertRedirect();

        $this->assertSame(1, SyncMasterRun::query()->count());
        Queue::assertPushed(CompareSyncMasters::class, 1);
    }

    #[Test]
    public function the_pair_must_be_two_connections_and_a_known_type(): void
    {
        $this->actingAs($this->admin())
            ->post(route('master-sync.pull'), ['master_type' => 'unknown', 'source_connection' => 'db2', 'target_connection' => 'db2'])
            ->assertSessionHasErrors(['master_type', 'target_connection']);
    }

    #[Test]
    public function a_record_page_explains_each_action_it_offers(): void
    {
        $record = $this->storedRecord([
            'comparison' => SyncMasterComparison::Different,
            'status' => SyncMasterStatus::Compared,
            'draft' => ['name' => 'Sayur Segar'],
            'target_id' => 30,
            'target_snapshot' => ['id' => 30, 'name' => 'sayur segar', 'active' => true],
            'differences' => [['field' => 'name', 'label' => 'Name', 'target' => 'sayur segar', 'source' => 'Sayur Segar']],
            'compared_hash' => str_repeat('b', 64),
        ]);

        $this->actingAs($this->admin())->get(route('master-sync.show', $record))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('master-sync/show')
                ->where('record.targetSnapshot.name', 'sayur segar')
                ->where('record.differences.0.source', 'Sayur Segar')
                ->where('record.comparedHash', str_repeat('b', 64))
                ->where('actions.0.action', 'update')
                ->where('actions.0.label', 'Update in db2')
                ->where('actions.0.description', 'Overwrites supplier category "sayur segar" (id 30) in db2 with the data from default. 1 field below changes; every other field stays as it is.')
                ->where('actions.0.warning', null)
                ->where('actions.1.action', 'create')
                ->where('actions.1.warning', 'db2 already has supplier category "sayur segar" (id 30) with the same key. The ERP may refuse the create, or keep both. Choose Update to change that one instead.'));
    }

    #[Test]
    public function a_customer_price_is_listed_under_its_own_type_and_its_update_explained(): void
    {
        $label = 'PT Serlok Mulyosari — SL00048 Nata de Coco (PCS, IDR) from 2026-11-01';
        $record = $this->storedRecord([
            'master_type' => SyncMasterType::CustomerPricelist,
            'source_key' => 'pt serlok mulyosari|SL00048|pcs|IDR|2026-11-01',
            'source_id' => 31,
            'source_label' => $label,
            'payload' => ['id' => 31, 'customerName' => 'PT Serlok Mulyosari', 'productCode' => 'SL00048', 'price' => 12500.5],
            'comparison' => SyncMasterComparison::Different,
            'status' => SyncMasterStatus::Compared,
            'draft' => ['customerId' => 70, 'productDetailId' => 5001, 'currencyId' => 10, 'price' => 12500.5],
            'target_id' => 77,
            'target_snapshot' => ['id' => 77, 'price' => 12000.0],
            'differences' => [
                ['field' => 'price', 'label' => 'Price', 'target' => '12000', 'source' => '12500.5'],
                ['field' => 'expireDate', 'label' => 'Expire date', 'target' => '2026-12-15', 'source' => '2026-12-31'],
            ],
            'compared_hash' => str_repeat('b', 64),
        ]);
        $this->storedRecord();

        $this->actingAs($this->admin())->get(route('master-sync.index', ['type' => 'customer-pricelist']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.type', 'customer-pricelist')
                ->where('masterTypes.1', ['value' => 'customer-pricelist', 'label' => 'Customer price'])
                ->has('records.data', 1)
                ->where('records.data.0.sourceLabel', $label));

        $this->actingAs($this->admin())->get(route('master-sync.show', $record))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('actions.0.description', sprintf('Overwrites customer price "%s" (id 77) in db2 with the data from default. 2 fields below change; every other field stays as it is.', $label)));
    }

    #[Test]
    public function a_supplier_price_create_is_explained_as_a_proposal_authorized_at_once(): void
    {
        $label = 'PT Sumber Pangan — BB-001 Beras Premium (KG, IDR) from 2026-11-01';
        $record = $this->storedRecord([
            'master_type' => SyncMasterType::Pricelist,
            'source_key' => 'SBA|BB-001|kg|IDR|2026-11-01',
            'source_id' => 31,
            'source_label' => $label,
            'payload' => ['id' => 31, 'supplierName' => 'PT Sumber Pangan', 'productCode' => 'BB-001', 'price' => 14500.25],
            'comparison' => SyncMasterComparison::New,
            'status' => SyncMasterStatus::Compared,
            'draft' => ['supplierId' => 140, 'productDetailId' => 5001, 'currencyId' => 7, 'price' => 14500.25],
            'compared_hash' => str_repeat('c', 64),
        ]);

        $this->actingAs($this->admin())->get(route('master-sync.index', ['type' => 'pricelist']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.type', 'pricelist')
                ->has('records.data', 1)
                ->where('records.data.0.sourceLabel', $label)
                ->where('records.data.0.comparedHash', str_repeat('c', 64))
                ->where('records.data.0.actions', ['create'])
                ->where('environment', 'staging_int'));

        $this->actingAs($this->admin())->get(route('master-sync.show', $record))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('actions.0.action', 'create')
                ->where('actions.0.description', sprintf(
                    'Creates a new supplier price "%s" in db2 with the data from default. It is proposed as a temporary pricelist and authorized at once, so it becomes an active price right away.',
                    $label,
                )));
    }

    #[Test]
    public function a_supplier_s_actions_say_what_happens_to_the_payment_method(): void
    {
        $record = $this->storedRecord([
            'master_type' => SyncMasterType::Supplier,
            'source_key' => 'code:SUP-001',
            'source_id' => 10,
            'source_label' => 'PT Sumber Pangan (SUP-001)',
            'payload' => ['id' => 10, 'name' => 'PT Sumber Pangan', 'code' => 'SUP-001'],
            'comparison' => SyncMasterComparison::Different,
            'status' => SyncMasterStatus::Compared,
            'draft' => ['name' => 'PT Sumber Pangan', 'code' => 'SUP-001', 'categoryId' => 50],
            'target_id' => 40,
            'target_snapshot' => ['id' => 40, 'name' => 'PT Sumber Pangan'],
            'differences' => [['field' => 'creditDays', 'label' => 'Credit terms (days)', 'target' => '14', 'source' => '30']],
            'compared_hash' => str_repeat('d', 64),
        ]);

        $this->actingAs($this->admin())->get(route('master-sync.show', $record))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('actions.0.action', 'update')
                ->where('actions.0.description', 'Overwrites supplier "PT Sumber Pangan" (id 40) in db2 with the data from default. 1 field below changes; every other field stays as it is. The payment method in db2 is kept: it is never copied.')
                ->where('actions.1.action', 'create')
                ->where('actions.1.description', 'Creates a new supplier "PT Sumber Pangan (SUP-001)" in db2 with the data from default. The payment method is not copied: set it in db2 afterwards.'));
    }

    #[Test]
    public function a_document_template_update_says_what_only_db2_has_is_kept(): void
    {
        $record = $this->storedRecord([
            'master_type' => SyncMasterType::DocumentTemplate,
            'source_key' => 'name:weekly kitchen order',
            'source_id' => 12,
            'source_label' => 'Weekly Kitchen Order',
            'payload' => ['id' => 12, 'name' => 'Weekly Kitchen Order'],
            'comparison' => SyncMasterComparison::Different,
            'status' => SyncMasterStatus::Compared,
            'draft' => ['name' => 'Weekly Kitchen Order', 'typeId' => 1],
            'target_id' => 40,
            'target_snapshot' => ['id' => 40, 'name' => 'Weekly Kitchen Order'],
            'differences' => [['field' => 'lines', 'label' => 'Products', 'target' => 'a', 'source' => 'b']],
            'compared_hash' => str_repeat('d', 64),
        ]);

        $this->actingAs($this->admin())->get(route('master-sync.show', $record))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('actions.0.action', 'update')
                ->where('actions.0.description', 'Overwrites document template "Weekly Kitchen Order" (id 40) in db2 with the data from default. 1 field below changes; every other field stays as it is. Branches, products and cost centers only db2 has stay on the template.'));
    }

    #[Test]
    public function sending_writes_the_record_with_the_chosen_action(): void
    {
        $writes = [];
        Http::fake(function (Request $request) use (&$writes) {
            if ($request->method() === 'GET') {
                return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'errors' => null, 'result' => [
                    'count' => 1, 'page' => 1, 'limit' => 100, 'next' => '', 'prev' => '',
                    'data' => [['supplierCategoryID' => 30, 'supplierCategoryName' => 'sayur segar', 'flagActive' => 1]],
                ]]);
            }

            $writes[] = $request->method().' '.$request->url();

            return Http::response(['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'errors' => null, 'result' => null]);
        });

        $record = $this->storedRecord();
        $admin = $this->admin();
        $this->actingAs($admin)->post(route('master-sync.compare'), $this->pair());
        $record->refresh();
        $this->assertSame(SyncMasterComparison::Different, $record->comparison);

        $this->actingAs($admin)
            ->post(route('master-sync.send', $record), ['action' => 'update', 'compared_hash' => $record->compared_hash])
            ->assertRedirect(route('master-sync.show', $record));

        $this->assertSame(['PUT '.self::TARGET_HOST.'/supplier/category/30'], $writes);
        $this->assertSame(SyncMasterStatus::Synced, $record->refresh()->status);
    }

    #[Test]
    public function a_send_needs_the_run_permission_and_a_comparison_hash(): void
    {
        $record = $this->storedRecord();
        $viewer = User::factory()->create();
        $viewer->givePermissionTo(Permission::ViewMasterSync->value);

        $this->actingAs($viewer)->post(route('master-sync.send', $record), ['action' => 'create', 'compared_hash' => str_repeat('b', 64)])->assertForbidden();
        $this->actingAs($this->admin())->post(route('master-sync.send', $record), ['action' => 'delete'])->assertSessionHasErrors(['action', 'compared_hash']);
    }

    #[Test]
    public function an_unconfirmed_send_is_settled_by_comparing_again(): void
    {
        $record = $this->storedRecord(['status' => SyncMasterStatus::Unconfirmed, 'comparison' => SyncMasterComparison::New, 'compared_hash' => str_repeat('b', 64), 'last_error' => 'No clear answer']);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('master-sync.settle', $record))->assertRedirect(route('master-sync.show', $record));

        $record->refresh();
        $this->assertSame(SyncMasterStatus::Pulled, $record->status);
        $this->assertNull($record->comparison);
        $this->assertNull($record->last_error);
        $this->assertTrue(AuditLog::query()->where('action', AuditAction::MasterSyncRecordSettled->value)->where('actor_id', $admin->id)->exists());

        $this->actingAs($admin)->post(route('master-sync.settle', $record))->assertSessionHasErrors('record');
    }
}
