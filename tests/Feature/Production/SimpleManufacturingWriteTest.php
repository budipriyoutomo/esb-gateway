<?php

namespace Tests\Feature\Production;

use App\Authorization\Role;
use App\Models\AuditLog;
use App\Models\IntegrationLog;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreSimpleManufacturing;

/**
 * Authorize / reject / delete of a simple manufacturing entry ([ESB-055],
 * S2): exactly one attempt, a definite failure reported as one, an ambiguous
 * one as "check before retrying", one write per entry at a time, and an
 * audit row with the person -- the ERP records the gateway's credential.
 */
class SimpleManufacturingWriteTest extends ProductionTestCase
{
    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/production/simple-manufacturing/'.CoreSimpleManufacturing::NUMBER;

    private function userWithRole(Role $role, string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        if ($permissions !== []) {
            $user->givePermissionTo(...$permissions);
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function decide(User $user, string $decision, array $extra = [], string $number = CoreSimpleManufacturing::NUMBER): TestResponse
    {
        return $this->actingAs($user)->post(route('simple-manufacturing.decisions.store', $number), ['decision' => $decision, ...$extra]);
    }

    private function destroy(User $user, string $number = CoreSimpleManufacturing::NUMBER): TestResponse
    {
        return $this->actingAs($user)->delete(route('simple-manufacturing.destroy', $number));
    }

    private function showRoute(): string
    {
        return route('simple-manufacturing.show', CoreSimpleManufacturing::NUMBER);
    }

    private function fakeOk(): void
    {
        Http::fake(['*' => Http::response(CoreSimpleManufacturing::write())]);
    }

    private function fakeTimeout(int &$attempts): void
    {
        Http::fake(function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });
    }

    #[Test]
    public function changing_an_entry_needs_esb_invoke_and_its_own_permission(): void
    {
        Http::fake();

        $this->post(route('simple-manufacturing.decisions.store', CoreSimpleManufacturing::NUMBER), ['decision' => 'authorize'])
            ->assertRedirect(route('login'));

        $operator = $this->userWithRole(Role::IntegrationOperator, 'simple-transfers.approve', 'simple-transfers.manage');
        $withoutInvoke = $this->userWithRole(Role::Viewer, 'simple-manufacturing.approve', 'simple-manufacturing.manage');
        $approver = $this->userWithRole(Role::IntegrationOperator, 'simple-manufacturing.approve');
        $manager = $this->userWithRole(Role::IntegrationOperator, 'simple-manufacturing.manage');

        foreach ([$operator, $withoutInvoke] as $user) {
            $this->decide($user, 'authorize')->assertForbidden();
            $this->destroy($user)->assertForbidden();
        }

        $this->destroy($approver)->assertForbidden();
        $this->decide($manager, 'authorize')->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function an_approver_can_authorize_the_entry(): void
    {
        $this->fakeOk();

        $approver = $this->userWithRole(Role::IntegrationOperator, 'simple-manufacturing.approve');

        $this->decide($approver, 'authorize')
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === self::UPSTREAM.'/authorize'
            && $request->data() === []);

        $audit = AuditLog::query()->sole();
        $this->assertSame('simple-manufacturing.authorized', $audit->action);
        $this->assertSame($approver->id, $audit->actor_id);
        $this->assertSame(CoreSimpleManufacturing::NUMBER, $audit->metadata['number']);
        $this->assertSame('esb', $audit->metadata['provider']);
        $this->assertSame('simple-manufacturing.authorize', IntegrationLog::query()->sole()->operation);
    }

    #[Test]
    public function a_rejection_sends_no_reason_the_vendor_does_not_take_one(): void
    {
        $this->fakeOk();

        $this->decide($this->userWithRole(Role::SuperAdmin), 'reject', ['reason' => 'Wrong BOM'])
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === self::UPSTREAM.'/reject'
            && $request->data() === []);

        $this->assertSame('simple-manufacturing.rejected', AuditLog::query()->sole()->action);
    }

    #[Test]
    public function a_bad_decision_is_refused_before_the_call(): void
    {
        Http::fake();

        $this->decide($this->userWithRole(Role::SuperAdmin), 'finish')->assertSessionHasErrors('decision');

        Http::assertNothingSent();
    }

    #[Test]
    public function a_number_without_a_digit_or_escaping_the_path_never_reaches_the_esb(): void
    {
        Http::fake();

        $admin = $this->userWithRole(Role::SuperAdmin);

        $this->decide($admin, 'authorize', number: 'upload')->assertNotFound();
        $this->destroy($admin, 'assembly')->assertNotFound();
        $this->actingAs($admin)
            ->post('/simple-manufacturing/SM1%2F..%2Fupload/decisions', ['decision' => 'authorize'])
            ->assertNotFound();

        Http::assertNothingSent();
    }

    #[Test]
    public function a_business_rejection_is_reported_and_not_retried(): void
    {
        Http::fake(['*' => Http::response(CoreSimpleManufacturing::write('EC03100003', 'Insufficient stock', 'fail'), 400)]);

        $this->decide($this->userWithRole(Role::SuperAdmin), 'authorize')
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        Http::assertSentCount(1);
        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function an_unknown_entry_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreSimpleManufacturing::write('EC03100004', 'Not Found', 'fail'), 400)]);

        $this->decide($this->userWithRole(Role::SuperAdmin), 'authorize')->assertNotFound();

        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function a_decision_timeout_is_not_retried_and_is_audited_as_unconfirmed(): void
    {
        $attempts = 0;
        $this->fakeTimeout($attempts);

        $this->decide($this->userWithRole(Role::SuperAdmin), 'authorize')
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.unconfirmedWrite.reference');

        $this->assertSame(1, $attempts);

        $audit = AuditLog::query()->sole();
        $this->assertSame('simple-manufacturing.write-unconfirmed', $audit->action);
        $this->assertSame('authorize', $audit->metadata['operation']);
        $this->assertSame(CoreSimpleManufacturing::NUMBER, $audit->metadata['number']);
        $this->assertNotEmpty($audit->metadata['correlation_id']);
    }

    #[Test]
    public function a_second_write_while_one_is_in_flight_is_refused(): void
    {
        Http::fake();

        $admin = $this->userWithRole(Role::SuperAdmin);
        $lock = Cache::lock('simple-manufacturing-write:'.CoreSimpleManufacturing::NUMBER, 60);
        $lock->get();

        try {
            $this->decide($admin, 'authorize')->assertSessionHas('inertia.flash_data.toast.type', 'warning');
            $this->destroy($admin)->assertSessionHas('inertia.flash_data.toast.type', 'warning');
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function a_manager_can_delete_the_entry(): void
    {
        $this->fakeOk();

        $manager = $this->userWithRole(Role::IntegrationOperator, 'simple-manufacturing.manage');

        $this->destroy($manager)
            ->assertRedirect(route('simple-manufacturing.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === self::UPSTREAM);

        $audit = AuditLog::query()->sole();
        $this->assertSame('simple-manufacturing.deleted', $audit->action);
        $this->assertSame($manager->id, $audit->actor_id);
        $this->assertSame('simple-manufacturing.delete', IntegrationLog::query()->sole()->operation);
    }

    #[Test]
    public function an_unconfirmed_delete_is_audited_and_lands_on_the_list(): void
    {
        $attempts = 0;
        $this->fakeTimeout($attempts);

        $this->destroy($this->userWithRole(Role::SuperAdmin))
            ->assertRedirect(route('simple-manufacturing.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(1, $attempts);
        $this->assertSame('delete', AuditLog::query()->sole()->metadata['operation']);
    }
}
