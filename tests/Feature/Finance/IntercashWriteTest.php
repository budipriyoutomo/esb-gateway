<?php

namespace Tests\Feature\Finance;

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
use Tests\Fixtures\CoreIntercash;

/**
 * Authorize / reject (no reason: the vendor takes none) / delete of an
 * intercash transfer ([ESB-067], S2): exactly one attempt, a definite
 * failure reported as one, an ambiguous one as "check before retrying", one
 * write per transfer at a time, and an audit row with the person.
 */
class IntercashWriteTest extends FinanceTestCase
{
    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/intercash/'.CoreIntercash::NUMBER;

    /**
     * @param  array<string, mixed>  $extra
     */
    private function decide(User $user, string $decision, array $extra = [], string $number = CoreIntercash::NUMBER): TestResponse
    {
        return $this->actingAs($user)->post(route('intercash.decisions.store', $number), ['decision' => $decision, ...$extra]);
    }

    private function destroy(User $user, string $number = CoreIntercash::NUMBER): TestResponse
    {
        return $this->actingAs($user)->delete(route('intercash.destroy', $number));
    }

    private function showRoute(): string
    {
        return route('intercash.show', CoreIntercash::NUMBER);
    }

    private function fakeTimeout(int &$attempts): void
    {
        Http::fake(function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });
    }

    #[Test]
    public function changing_a_transfer_needs_esb_invoke_and_its_own_permission(): void
    {
        Http::fake();

        $this->post(route('intercash.decisions.store', CoreIntercash::NUMBER), ['decision' => 'authorize'])
            ->assertRedirect(route('login'));

        $operator = $this->userWithRole(Role::IntegrationOperator, 'receipts.approve', 'receipts.manage');
        $withoutInvoke = $this->userWithRole(Role::Viewer, 'intercash.approve', 'intercash.manage');
        $approver = $this->userWithRole(Role::IntegrationOperator, 'intercash.approve');
        $manager = $this->userWithRole(Role::IntegrationOperator, 'intercash.manage');

        foreach ([$operator, $withoutInvoke] as $user) {
            $this->decide($user, 'authorize')->assertForbidden();
            $this->destroy($user)->assertForbidden();
        }

        $this->destroy($approver)->assertForbidden();
        $this->decide($manager, 'authorize')->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function an_approver_can_authorize_the_transfer(): void
    {
        Http::fake(['*' => Http::response(CoreIntercash::write(result: CoreIntercash::detailResult(['statusID' => 3, 'statusName' => 'Authorized'])))]);

        $approver = $this->userWithRole(Role::IntegrationOperator, 'intercash.approve');

        $this->decide($approver, 'authorize')
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === self::UPSTREAM.'/authorize'
            && $request->data() === []);

        $audit = AuditLog::query()->sole();
        $this->assertSame('intercash.authorized', $audit->action);
        $this->assertSame($approver->id, $audit->actor_id);
        $this->assertSame(CoreIntercash::NUMBER, $audit->metadata['number']);
        $this->assertSame('intercash.authorize', IntegrationLog::query()->sole()->operation);
    }

    #[Test]
    public function a_rejection_sends_no_reason_the_vendor_does_not_take_one(): void
    {
        Http::fake(['*' => Http::response(CoreIntercash::write())]);

        $this->decide($this->userWithRole(Role::SuperAdmin), 'reject', ['reason' => 'Wrong account'])
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === self::UPSTREAM.'/reject'
            && $request->data() === []);

        $audit = AuditLog::query()->sole();
        $this->assertSame('intercash.rejected', $audit->action);
        $this->assertArrayNotHasKey('reason', $audit->metadata);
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

        $this->decide($admin, 'authorize', number: 'export')->assertNotFound();
        $this->destroy($admin, 'export')->assertNotFound();
        $this->actingAs($admin)
            ->post('/intercash/IC1%2F..%2Fx/decisions', ['decision' => 'authorize'])
            ->assertNotFound();

        Http::assertNothingSent();
    }

    #[Test]
    public function a_business_rejection_is_reported_and_not_retried(): void
    {
        Http::fake(['*' => Http::response(CoreIntercash::write('EC03100003', 'Period is closed', 'fail'), 400)]);

        $this->decide($this->userWithRole(Role::SuperAdmin), 'authorize')
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'error');

        Http::assertSentCount(1);
        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function a_decision_timeout_is_not_retried_and_is_audited_as_unconfirmed(): void
    {
        $attempts = 0;
        $this->fakeTimeout($attempts);

        $this->decide($this->userWithRole(Role::SuperAdmin), 'reject')
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.unconfirmedWrite.reference');

        $this->assertSame(1, $attempts);

        $audit = AuditLog::query()->sole();
        $this->assertSame('intercash.write-unconfirmed', $audit->action);
        $this->assertSame('reject', $audit->metadata['operation']);
    }

    #[Test]
    public function a_second_write_while_one_is_in_flight_is_refused(): void
    {
        Http::fake();

        $admin = $this->userWithRole(Role::SuperAdmin);
        $lock = Cache::lock('intercash-write:'.CoreIntercash::NUMBER, 60);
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
    public function a_manager_can_delete_the_transfer(): void
    {
        Http::fake(['*' => Http::response(CoreIntercash::write(result: ['intercashNum' => CoreIntercash::NUMBER]))]);

        $manager = $this->userWithRole(Role::IntegrationOperator, 'intercash.manage');

        $this->destroy($manager)
            ->assertRedirect(route('intercash.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === self::UPSTREAM);

        $audit = AuditLog::query()->sole();
        $this->assertSame('intercash.deleted', $audit->action);
        $this->assertSame('intercash.delete', IntegrationLog::query()->sole()->operation);
    }
}
