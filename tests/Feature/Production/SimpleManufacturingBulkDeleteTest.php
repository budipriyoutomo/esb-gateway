<?php

namespace Tests\Feature\Production;

use App\Authorization\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreSimpleManufacturing;

/**
 * Deleting several simple manufacturing entries at once from the list ([ESB-055]). The ESB
 * deletes one entry per call, so the gateway sends one guarded delete
 * per number: each audited on its own, one failing never stopping the rest,
 * and the outcome summarised in one toast.
 */
class SimpleManufacturingBulkDeleteTest extends ProductionTestCase
{
    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/production/simple-manufacturing/';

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
        return $this->actingAs($user)->post(route('simple-manufacturing.bulk-destroy'), ['numbers' => $numbers]);
    }

    #[Test]
    public function deleting_several_needs_esb_invoke_and_manage(): void
    {
        Http::fake();

        $this->post(route('simple-manufacturing.bulk-destroy'), ['numbers' => ['SM1']])->assertRedirect(route('login'));

        $approver = $this->userWithRole(Role::IntegrationOperator, 'simple-manufacturing.approve');
        $withoutInvoke = $this->userWithRole(Role::Viewer, 'simple-manufacturing.manage');

        $this->destroyMany($approver, ['SM1'])->assertForbidden();
        $this->destroyMany($withoutInvoke, ['SM1'])->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function a_bad_list_of_numbers_is_refused_before_any_call(): void
    {
        Http::fake();

        $admin = $this->admin();

        $this->destroyMany($admin, [])->assertSessionHasErrors('numbers');
        $this->destroyMany($admin, 'SM1')->assertSessionHasErrors('numbers');
        $this->destroyMany($admin, ['upload'])->assertSessionHasErrors('numbers.0');
        $this->destroyMany($admin, ['SM1/../upload'])->assertSessionHasErrors('numbers.0');
        $this->destroyMany($admin, ['SM1', 'SM1'])->assertSessionHasErrors('numbers.1');
        $this->destroyMany($admin, array_map(fn (int $i): string => 'SM'.$i, range(1, 101)))
            ->assertSessionHasErrors('numbers');

        Http::assertNothingSent();
    }

    #[Test]
    public function a_manager_can_delete_several_entries(): void
    {
        Http::fake(['*' => Http::response(CoreSimpleManufacturing::write())]);

        $manager = $this->userWithRole(Role::IntegrationOperator, 'simple-manufacturing.manage');

        $this->destroyMany($manager, ['SM1', 'SM2', 'SM3'])
            ->assertRedirect(route('simple-manufacturing.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success')
            ->assertSessionHas('inertia.flash_data.toast.message', '3 simple manufacturing entries were deleted.');

        Http::assertSentCount(3);

        foreach (['SM1', 'SM2', 'SM3'] as $number) {
            Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
                && $request->url() === self::UPSTREAM.$number);
        }

        $audits = AuditLog::query()->orderBy('id')->get();
        $this->assertSame(['simple-manufacturing.deleted'], $audits->pluck('action')->unique()->values()->all());
        $this->assertSame(['SM1', 'SM2', 'SM3'], $audits->pluck('metadata.number')->all());
        $this->assertSame([$manager->id], $audits->pluck('actor_id')->unique()->values()->all());
    }

    #[Test]
    public function it_returns_to_the_list_the_person_came_from(): void
    {
        Http::fake(['*' => Http::response(CoreSimpleManufacturing::write())]);

        $from = route('simple-manufacturing.index', ['statusId' => 1, 'page' => 2]);

        $this->actingAs($this->admin())
            ->from($from)
            ->post(route('simple-manufacturing.bulk-destroy'), ['numbers' => ['SM1']])
            ->assertRedirect($from)
            ->assertSessionHas('inertia.flash_data.toast.message', 'Simple manufacturing SM1 was deleted.');
    }

    #[Test]
    public function one_failure_does_not_stop_the_rest_and_is_reported(): void
    {
        Http::fake([
            self::UPSTREAM.'SM2' => Http::response(CoreSimpleManufacturing::write('EC03100003', 'Stock already used', 'fail'), 400),
            self::UPSTREAM.'SM4' => Http::response(CoreSimpleManufacturing::write('EC03100004', 'Not Found', 'fail'), 400),
            '*' => Http::response(CoreSimpleManufacturing::write()),
        ]);

        $response = $this->destroyMany($this->admin(), ['SM1', 'SM2', 'SM3', 'SM4'])
            ->assertRedirect(route('simple-manufacturing.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $message = (string) session('inertia.flash_data.toast.message');
        $this->assertStringContainsString('2 of 4 simple manufacturing entries were deleted.', $message);
        $this->assertStringContainsString('Could not delete SM2, SM4.', $message);

        Http::assertSentCount(4);
        $this->assertSame(['SM1', 'SM3'], AuditLog::query()->orderBy('id')->get()->pluck('metadata.number')->all());
        $response->assertSessionHasNoErrors();
    }

    #[Test]
    public function when_none_is_deleted_it_is_an_error(): void
    {
        Http::fake(['*' => Http::response(CoreSimpleManufacturing::write('EC03100003', 'Stock already used', 'fail'), 400)]);

        $this->destroyMany($this->admin(), ['SM1', 'SM2'])
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        $this->assertStringContainsString('None of the 2 simple manufacturing entries was deleted.', (string) session('inertia.flash_data.toast.message'));
        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function an_unconfirmed_delete_is_audited_and_reported_as_check_before_retrying(): void
    {
        $attempts = 0;
        Http::fake(function (Request $request) use (&$attempts) {
            $attempts++;

            if (str_ends_with($request->url(), '/SM2')) {
                throw new ConnectionException('cURL error 28: Operation timed out');
            }

            return Http::response(CoreSimpleManufacturing::write());
        });

        $this->destroyMany($this->admin(), ['SM1', 'SM2'])
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $message = (string) session('inertia.flash_data.toast.message');
        $this->assertStringContainsString('1 of 2 simple manufacturing entries were deleted.', $message);
        $this->assertStringContainsString('The ERP did not confirm deleting SM2', $message);

        // One attempt each: a delete is never retried.
        $this->assertSame(2, $attempts);

        $actions = AuditLog::query()->orderBy('id')->get()->map(fn (AuditLog $audit): string => $audit->action.':'.$audit->metadata['number'])->all();
        $this->assertSame(['simple-manufacturing.deleted:SM1', 'simple-manufacturing.write-unconfirmed:SM2'], $actions);
    }

    #[Test]
    public function an_entry_with_a_write_in_flight_is_skipped(): void
    {
        Http::fake(['*' => Http::response(CoreSimpleManufacturing::write())]);

        $lock = Cache::lock('simple-manufacturing-write:SM2', 60);
        $lock->get();

        try {
            $this->destroyMany($this->admin(), ['SM1', 'SM2'])
                ->assertSessionHas('inertia.flash_data.toast.type', 'warning');
        } finally {
            $lock->release();
        }

        $this->assertStringContainsString('SM2 is still being changed', (string) session('inertia.flash_data.toast.message'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::UPSTREAM.'SM1');
    }
}
