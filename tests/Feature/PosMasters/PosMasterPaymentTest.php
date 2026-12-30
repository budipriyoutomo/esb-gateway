<?php

namespace Tests\Feature\PosMasters;

use App\Authorization\Role;
use App\Models\AuditLog;
use App\Models\ClosingPaymentMapping;
use App\Models\ClosingPaymentName;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\ClosingRecaps\HoldsClosingRecaps;
use Tests\Fixtures\ClosingTotals;
use Tests\TestCase;

/**
 * Payment methods the POS sent in closing recaps, given an ERP account one
 * by one (ADR-045). The ESB has no way to create a payment method, so
 * nothing here calls it. Outlet STTSM's recap carries Cash and QRIS.
 */
class PosMasterPaymentTest extends TestCase
{
    use HoldsClosingRecaps;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->holdRecap(ClosingTotals::twoPurposes());
        Http::fake();
    }

    private function operator(): User
    {
        return $this->userWithRole(Role::IntegrationOperator);
    }

    private function map(string $method, string $outlet = ''): void
    {
        ClosingPaymentMapping::query()->create([
            'payment_method' => $method, 'outlet_code' => $outlet, 'coa_no' => '1 1 01 01', 'coa_name' => 'Kas', 'merchant_discount_rate' => 0,
        ]);
    }

    private function nameInEsb(string $method, string $esbName): void
    {
        ClosingPaymentName::query()->create([
            'method_key' => ClosingPaymentMapping::keyOf($method), 'payment_method' => $method, 'esb_name' => $esbName,
        ]);
    }

    /**
     * @param  list<array{paymentMethod: string, esbName: string|null}>  $names
     */
    private function saveNames(array $names, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->operator())->put(route('pos-masters.payments.names.update'), ['names' => $names]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function store(string $method, array $overrides = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->operator())->post(
            route('pos-masters.payments.store', $method),
            ['esbName' => 'QRIS', 'outletCode' => null, 'coaNo' => '1 1 02 05', 'coaName' => 'Bank QRIS', 'merchantDiscountRate' => 0.7, ...$overrides],
        );
    }

    #[Test]
    public function the_pages_need_their_permissions(): void
    {
        $viewer = $this->userWithRole(Role::Viewer);
        $itAdmin = $this->userWithRole(Role::ItAdmin);

        $this->actingAs($viewer)->get(route('pos-masters.payments'))->assertForbidden();
        $this->actingAs($itAdmin)->get(route('pos-masters.payments'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canAdd', false));
        $this->actingAs($itAdmin)->get(route('pos-masters.payments.create', 'Cash'))->assertForbidden();
        $this->store('Cash', user: $itAdmin)->assertForbidden();
        $this->actingAs($itAdmin)->get(route('pos-masters.payments.names'))->assertForbidden();
        $this->saveNames([['paymentMethod' => 'Cash', 'esbName' => 'CASH']], $itAdmin)->assertForbidden();
    }

    #[Test]
    public function the_list_says_which_methods_have_no_account_and_where(): void
    {
        $this->map('CASH');
        $this->nameInEsb('cash', 'CASH Tunai');

        $this->actingAs($this->operator())->get(route('pos-masters.payments'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('pos-masters/payments')
                ->where('canAdd', true)
                ->where('counts', ['new' => 1, 'unnamed' => 0, 'mapped' => 1])
                ->has('payments', 2)
                ->where('payments.0.paymentMethod', 'QRIS')
                ->where('payments.0.state', 'new')
                ->where('payments.0.missingOutlets', ['STTSM'])
                ->where('payments.0.recaps', 1)
                ->where('payments.1.paymentMethod', 'Cash')
                ->where('payments.1.state', 'mapped')
                ->where('payments.1.esbName', 'CASH Tunai')
                ->where('payments.1.accounts.0.coaNo', '1 1 01 01'));

        Http::assertNothingSent();
    }

    #[Test]
    public function an_account_at_one_outlet_does_not_cover_another(): void
    {
        $this->holdRecap(ClosingTotals::twoPurposes(['outlet' => ['code' => 'JKT01']]));
        $this->map('Cash', 'STTSM');

        $this->actingAs($this->operator())->get(route('pos-masters.payments', ['state' => 'new', 'search' => 'cas']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('counts', ['new' => 2, 'unnamed' => 0, 'mapped' => 0])
                ->has('payments', 1)
                ->where('payments.0.missingOutlets', ['JKT01']));
    }

    #[Test]
    public function the_form_shows_the_method_and_the_outlets_still_free(): void
    {
        $this->holdRecap(ClosingTotals::twoPurposes(['outlet' => ['code' => 'JKT01']]));
        $this->map('Cash', 'STTSM');

        $this->actingAs($this->operator())->get(route('pos-masters.payments.create', 'cash'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('pos-masters/payment-form')
                ->where('payment.paymentMethod', 'Cash')
                ->where('hasDefault', false)
                ->where('outlets', [['code' => 'JKT01', 'name' => null]]));
    }

    #[Test]
    public function an_account_is_saved_under_the_pos_name_and_audited(): void
    {
        $this->store('qris')->assertSessionHasNoErrors()
            ->assertRedirect(route('pos-masters.payments'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $mapping = ClosingPaymentMapping::query()->sole();
        $this->assertSame('QRIS', $mapping->payment_method);
        $this->assertSame('', $mapping->outlet_code);
        $this->assertSame('1 1 02 05', $mapping->coa_no);
        // Both halves of what Push Sales needs, each audited.
        $this->assertSame('QRIS', ClosingPaymentName::query()->sole()->esb_name);
        $this->assertSame(2, AuditLog::query()->where('action', 'closing-mapping.saved')->count());
        Http::assertNothingSent();
    }

    #[Test]
    public function an_existing_account_is_not_written_over(): void
    {
        $this->map('Cash');

        $this->store('Cash')->assertSessionHasErrors('outletCode');
        $this->store('Cash', ['outletCode' => 'STTSM'])->assertSessionHasNoErrors();

        $this->assertSame(['1 1 01 01', '1 1 02 05'], ClosingPaymentMapping::query()->orderBy('outlet_code')->pluck('coa_no')->all());
    }

    #[Test]
    public function a_method_the_pos_never_sent_is_not_found_and_input_is_checked(): void
    {
        $this->actingAs($this->operator())->get(route('pos-masters.payments.create', 'Gold'))->assertNotFound();
        $this->store('Gold')->assertNotFound();
        $this->store('Cash', ['coaNo' => ''])->assertSessionHasErrors('coaNo');
        $this->store('Cash', ['esbName' => ' '])->assertSessionHasErrors('esbName');
        $this->store('Cash', ['merchantDiscountRate' => ''])->assertSessionHasErrors('merchantDiscountRate');

        $this->assertSame(0, ClosingPaymentMapping::query()->count());
    }

    #[Test]
    public function an_account_without_an_esb_name_is_its_own_status(): void
    {
        $this->map('Cash');

        $this->actingAs($this->operator())->get(route('pos-masters.payments', ['state' => 'unnamed']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('counts', ['new' => 1, 'unnamed' => 1, 'mapped' => 0])
                ->has('payments', 1)
                ->where('payments.0.paymentMethod', 'Cash')
                ->where('payments.0.esbName', null));
    }

    #[Test]
    public function many_esb_names_are_saved_at_once(): void
    {
        $this->nameInEsb('Cash', 'OLD');

        $this->actingAs($this->operator())->get(route('pos-masters.payments.names'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('pos-masters/payment-names')
                ->where('names', [
                    ['paymentMethod' => 'Cash', 'esbName' => 'OLD', 'recaps' => 1],
                    ['paymentMethod' => 'QRIS', 'esbName' => null, 'recaps' => 1],
                ]));

        $this->saveNames([
            ['paymentMethod' => 'Cash', 'esbName' => ' CASH Tunai '],
            ['paymentMethod' => 'QRIS', 'esbName' => 'QRIS'],
        ])->assertSessionHasNoErrors()->assertRedirect(route('pos-masters.payments'));
        $this->assertSame(['CASH Tunai', 'QRIS'], ClosingPaymentName::query()->orderBy('method_key')->pluck('esb_name')->all());
        $this->assertSame(2, AuditLog::query()->count());

        // Unchanged is not written; blank removes.
        $this->saveNames([
            ['paymentMethod' => 'Cash', 'esbName' => 'CASH Tunai'],
            ['paymentMethod' => 'QRIS', 'esbName' => null],
        ])->assertSessionHasNoErrors();
        $this->assertSame('CASH', ClosingPaymentName::query()->sole()->method_key);
        $this->assertSame(3, AuditLog::query()->count());
        Http::assertNothingSent();
    }

    #[Test]
    public function names_are_checked_before_any_is_saved(): void
    {
        $this->saveNames([['paymentMethod' => 'Cash', 'esbName' => 'CASH'], ['paymentMethod' => 'Gold', 'esbName' => 'GOLD']])
            ->assertSessionHasErrors('names.1.esbName');
        $this->saveNames([['paymentMethod' => 'Cash', 'esbName' => str_repeat('x', 101)]])
            ->assertSessionHasErrors('names.0.esbName');

        $this->assertSame(0, ClosingPaymentName::query()->count());
    }

    #[Test]
    public function a_method_name_with_a_slash_reaches_its_form(): void
    {
        $this->holdRecap(ClosingTotals::revision3([
            'outlet' => ['code' => 'JKT01'],
            'sales' => [ClosingTotals::sales(['payments' => [ClosingTotals::payment(['paymentMethod' => 'Debit/Credit BCA'])]])],
        ]));

        $this->actingAs($this->operator())
            ->get('/pos-masters/payment-methods/add/'.rawurlencode('Debit/Credit BCA'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payment.paymentMethod', 'Debit/Credit BCA'));
    }
}
