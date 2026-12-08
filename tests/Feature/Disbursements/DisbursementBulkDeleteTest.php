<?php

namespace Tests\Feature\Disbursements;

use App\Authorization\Role;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreDisbursement;
use Tests\TestCase;

/**
 * Deleting several disbursements at once from the list ([ESB-038]). The ESB
 * deletes one disbursement per call, so the gateway sends one guarded delete
 * per number: each audited on its own, one failing never stopping the rest,
 * and the outcome summarised in one toast.
 */
class DisbursementBulkDeleteTest extends TestCase
{
    use RefreshDatabase;

    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/finance/disbursement/';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->seed(RolePermissionSeeder::class);

        config()->set('esb.environment', 'staging_int');
        config()->set('esb.auth.mechanism', 'static_token');
        config()->set('esb.auth.static_token', 'a-static-api-key');
        config()->set('esb.retry.base_delay_ms', 0);
    }

    private function userWithRole(Role $role, string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        if ($permissions !== []) {
            $user->givePermissionTo(...$permissions);
        }

        return $user;
    }

    private function admin(): User
    {
        return $this->userWithRole(Role::SuperAdmin);
    }

    /**
     * @param  mixed  $numbers
     */
    private function destroyMany(User $user, $numbers): TestResponse
    {
        return $this->actingAs($user)->post(route('disbursements.bulk-destroy'), ['numbers' => $numbers]);
    }

    #[Test]
    public function deleting_several_needs_esb_invoke_and_manage(): void
    {
        Http::fake();

        $this->post(route('disbursements.bulk-destroy'), ['numbers' => ['DB1']])->assertRedirect(route('login'));

        $approver = $this->userWithRole(Role::IntegrationOperator, 'disbursements.approve');
        $withoutInvoke = $this->userWithRole(Role::Viewer, 'disbursements.manage');

        $this->destroyMany($approver, ['DB1'])->assertForbidden();
        $this->destroyMany($withoutInvoke, ['DB1'])->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function a_bad_list_of_numbers_is_refused_before_any_call(): void
    {
        Http::fake();

        $admin = $this->admin();

        $this->destroyMany($admin, [])->assertSessionHasErrors('numbers');
        $this->destroyMany($admin, 'DB1')->assertSessionHasErrors('numbers');
        $this->destroyMany($admin, ['import'])->assertSessionHasErrors('numbers.0');
        $this->destroyMany($admin, ['DB1/../import'])->assertSessionHasErrors('numbers.0');
        $this->destroyMany($admin, ['DB1', 'DB1'])->assertSessionHasErrors('numbers.1');
        $this->destroyMany($admin, array_map(fn (int $i): string => 'DB'.$i, range(1, 101)))
            ->assertSessionHasErrors('numbers');

        Http::assertNothingSent();
    }

    #[Test]
    public function a_manager_can_delete_several_disbursements(): void
    {
        Http::fake(['*' => Http::response(CoreDisbursement::writeEnvelope())]);

        $manager = $this->userWithRole(Role::IntegrationOperator, 'disbursements.manage');

        $this->destroyMany($manager, ['DB1', 'DB2', 'DB3'])
            ->assertRedirect(route('disbursements.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success')
            ->assertSessionHas('inertia.flash_data.toast.message', '3 disbursements were deleted.');

        Http::assertSentCount(3);

        foreach (['DB1', 'DB2', 'DB3'] as $number) {
            Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
                && $request->url() === self::UPSTREAM.$number);
        }

        $audits = AuditLog::query()->orderBy('id')->get();
        $this->assertSame(['disbursement.deleted'], $audits->pluck('action')->unique()->values()->all());
        $this->assertSame(['DB1', 'DB2', 'DB3'], $audits->pluck('metadata.number')->all());
        $this->assertSame([$manager->id], $audits->pluck('actor_id')->unique()->values()->all());
    }

    #[Test]
    public function it_returns_to_the_list_the_person_came_from(): void
    {
        Http::fake(['*' => Http::response(CoreDisbursement::writeEnvelope())]);

        $from = route('disbursements.index', ['statusId' => 1, 'page' => 2]);

        $this->actingAs($this->admin())
            ->from($from)
            ->post(route('disbursements.bulk-destroy'), ['numbers' => ['DB1']])
            ->assertRedirect($from)
            ->assertSessionHas('inertia.flash_data.toast.message', 'Disbursement DB1 was deleted.');
    }

    #[Test]
    public function one_failure_does_not_stop_the_rest_and_is_reported(): void
    {
        Http::fake([
            self::UPSTREAM.'DB2' => Http::response(CoreDisbursement::writeEnvelope('EC03100003', 'Only New documents can be deleted', 'fail'), 400),
            self::UPSTREAM.'DB4' => Http::response(CoreDisbursement::writeEnvelope('EC03100004', 'Not Found', 'fail'), 400),
            '*' => Http::response(CoreDisbursement::writeEnvelope()),
        ]);

        $response = $this->destroyMany($this->admin(), ['DB1', 'DB2', 'DB3', 'DB4'])
            ->assertRedirect(route('disbursements.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $message = (string) session('inertia.flash_data.toast.message');
        $this->assertStringContainsString('2 of 4 disbursements were deleted.', $message);
        $this->assertStringContainsString('Could not delete DB2, DB4.', $message);

        Http::assertSentCount(4);
        $this->assertSame(['DB1', 'DB3'], AuditLog::query()->orderBy('id')->get()->pluck('metadata.number')->all());
        $response->assertSessionHasNoErrors();
    }

    #[Test]
    public function when_none_is_deleted_it_is_an_error(): void
    {
        Http::fake(['*' => Http::response(CoreDisbursement::writeEnvelope('EC03100003', 'Only New documents can be deleted', 'fail'), 400)]);

        $this->destroyMany($this->admin(), ['DB1', 'DB2'])
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        $this->assertStringContainsString('None of the 2 disbursements was deleted.', (string) session('inertia.flash_data.toast.message'));
        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function an_unconfirmed_delete_is_audited_and_reported_as_check_before_retrying(): void
    {
        $attempts = 0;
        Http::fake(function (Request $request) use (&$attempts) {
            $attempts++;

            if (str_ends_with($request->url(), '/DB2')) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response(CoreDisbursement::writeEnvelope());
        });

        $this->destroyMany($this->admin(), ['DB1', 'DB2'])
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $message = (string) session('inertia.flash_data.toast.message');
        $this->assertStringContainsString('1 of 2 disbursements were deleted.', $message);
        $this->assertStringContainsString('The ERP did not confirm deleting DB2', $message);

        // One attempt each: a delete is never retried.
        $this->assertSame(2, $attempts);

        $actions = AuditLog::query()->orderBy('id')->get()->map(fn (AuditLog $audit): string => $audit->action.':'.$audit->metadata['number'])->all();
        $this->assertSame(['disbursement.deleted:DB1', 'disbursement.write-unconfirmed:DB2'], $actions);
    }

    #[Test]
    public function a_disbursement_with_a_write_in_flight_is_skipped(): void
    {
        Http::fake(['*' => Http::response(CoreDisbursement::writeEnvelope())]);

        $lock = Cache::lock('disbursement-write:DB2', 60);
        $lock->get();

        try {
            $this->destroyMany($this->admin(), ['DB1', 'DB2'])
                ->assertSessionHas('inertia.flash_data.toast.type', 'warning');
        } finally {
            $lock->release();
        }

        $this->assertStringContainsString('DB2 is still being changed', (string) session('inertia.flash_data.toast.message'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::UPSTREAM.'DB1');
    }
}
