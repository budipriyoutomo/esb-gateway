<?php

namespace Tests\Feature\PaymentMethods;

use App\Authorization\Role;
use App\Models\IntegrationLog;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The ESB's payment methods of one branch, read-only: POST
 * /external/general/get-payment-method on the POS host ([ESB-028], ADR-047).
 */
class PaymentMethodTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://int-erp.esb.co.id/external/general/get-payment-method';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
        $this->seed(RolePermissionSeeder::class);

        config()->set('esb.environment', 'staging');
        config()->set('esb.auth.mechanism', 'static_token');
        config()->set('esb.auth.static_token', 'a-static-api-key');
        config()->set('esb.auth.families.pos', [
            'mechanism' => 'basic',
            'static_token' => null,
            'username' => 'backend',
            'password' => 'backend-secret',
        ]);
        config()->set('esb.retry.base_delay_ms', 0);
    }

    private function userWithRole(Role $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    /**
     * The vendor's documented success: groups keyed "1", "2", no envelope.
     *
     * @return array<int, array<string, mixed>>
     */
    private function response(): array
    {
        return [
            1 => ['paymentMethodType' => 'CASH', 'paymentMethods' => [
                ['paymentMethodID' => 9, 'paymentMethodCode' => 'CASH', 'paymentMethodName' => 'CASH'],
            ]],
            2 => ['paymentMethodType' => 'CARD', 'paymentMethods' => [
                ['paymentMethodID' => '12', 'paymentMethodCode' => 'BCA', 'paymentMethodName' => 'DEBIT BCA'],
                ['paymentMethodID' => 13, 'paymentMethodCode' => '', 'paymentMethodName' => 'VISA'],
                ['paymentMethodID' => 14, 'paymentMethodCode' => 'X', 'paymentMethodName' => ''],
                'not a row',
            ]],
        ];
    }

    #[Test]
    public function reading_payment_methods_needs_esb_invoke(): void
    {
        Http::fake();

        $this->get(route('payment-methods.index'))->assertRedirect(route('login'));

        foreach ([Role::Viewer, Role::ItAdmin] as $role) {
            $this->actingAs($this->userWithRole($role))
                ->get(route('payment-methods.index', ['branchCode' => 'OUT1']))
                ->assertForbidden();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function nothing_is_asked_before_a_branch_is_chosen(): void
    {
        Http::fake();

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->get(route('payment-methods.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('payment-methods/index')
                ->where('paymentMethods', null)
                ->where('notConfigured', false)
                ->where('filters', []));

        Http::assertNothingSent();
    }

    #[Test]
    public function an_operator_sees_a_branchs_payment_methods(): void
    {
        Http::fake([self::URL => Http::response($this->response())]);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->get(route('payment-methods.index', ['branchCode' => ' OUT1 ']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                // A method without a name is dropped: the name is what the ESB matches.
                ->has('paymentMethods', 3)
                ->where('paymentMethods.0', ['provider' => 'esb', 'id' => 9, 'code' => 'CASH', 'name' => 'CASH', 'type' => 'CASH'])
                ->where('paymentMethods.1.id', 12)
                ->where('paymentMethods.1.type', 'CARD')
                ->where('paymentMethods.2.code', null)
                ->where('filters', ['branchCode' => 'OUT1']));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::URL
            && $request->data() === ['filterBranchCode' => 'OUT1']
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('backend:backend-secret')));

        $log = IntegrationLog::query()->sole();
        $this->assertSame('payment-methods.list', $log->operation);
        $this->assertSame(IntegrationLog::OUTCOME_SUCCESS, $log->outcome);
    }

    #[Test]
    public function the_list_can_be_searched_by_name_code_or_type(): void
    {
        Http::fake([self::URL => Http::response($this->response())]);
        $this->actingAs($this->userWithRole(Role::IntegrationOperator));

        foreach (['debit' => 1, 'bca' => 1, 'card' => 2, 'zzz' => 0] as $search => $count) {
            $this->get(route('payment-methods.index', ['branchCode' => 'OUT1', 'search' => $search]))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->has('paymentMethods', $count)
                    ->where('filters', ['branchCode' => 'OUT1', 'search' => $search]));
        }
    }

    #[Test]
    public function a_branch_without_payment_methods_is_an_empty_list(): void
    {
        Http::fake([self::URL => Http::response([])]);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->get(route('payment-methods.index', ['branchCode' => 'OUT1']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('paymentMethods', []));
    }

    #[Test]
    public function without_its_own_credential_the_pos_host_is_never_called(): void
    {
        Http::fake();
        // Unset means "inherit": the Core token must not go to this host.
        config()->set('esb.auth.families.pos.mechanism', null);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->get(route('payment-methods.index', ['branchCode' => 'OUT1']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('paymentMethods', null)
                ->where('notConfigured', true));

        Http::assertNothingSent();
    }

    #[Test]
    public function an_environment_without_a_pos_host_is_reported_as_not_configured(): void
    {
        Http::fake();
        config()->set('esb.environment', 'staging_int');

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->get(route('payment-methods.index', ['branchCode' => 'OUT1']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('notConfigured', true));

        Http::assertNothingSent();
    }

    #[Test]
    public function a_refused_credential_is_an_upstream_failure_and_is_not_retried(): void
    {
        Http::fake([self::URL => Http::response([['name' => 'Unauthorized', 'message' => 'no', 'status' => 401]], 401)]);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->get(route('payment-methods.index', ['branchCode' => 'OUT1']))
            ->assertStatus(502);

        Http::assertSentCount(1);
        $this->assertSame('authentication', IntegrationLog::query()->sole()->outcome);
    }

    #[Test]
    public function an_unknown_branch_is_a_refusal_not_an_empty_list(): void
    {
        // Documented under "success", so it may come with HTTP 200.
        Http::fake([self::URL => Http::response(['errors' => ['branchCode' => ['Branch Code cannot be blank.']]])]);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->get(route('payment-methods.index', ['branchCode' => 'NOPE']))
            ->assertStatus(422);

        $this->assertSame('validation', IntegrationLog::query()->sole()->outcome);
    }

    #[Test]
    public function a_too_long_branch_code_is_refused_by_the_gateway(): void
    {
        Http::fake();

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->get(route('payment-methods.index', ['branchCode' => str_repeat('x', 51)]))
            ->assertSessionHasErrors('branchCode');

        Http::assertNothingSent();
    }
}
