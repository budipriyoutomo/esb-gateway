<?php

namespace Tests\Feature\CustomerPricelists;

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
use Tests\Fixtures\CoreCustomerPricelist;
use Tests\TestCase;

/**
 * ESB Core customer pricelists, list and detail ([ESB-070], S1). The list
 * has no free-text search: customer and product are separate filters.
 */
class CustomerPricelistTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://stg7.esb.co.id/core-int/customer-pricelist';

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

    private function operator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::IntegrationOperator->value);

        return $user;
    }

    #[Test]
    public function reading_needs_esb_invoke(): void
    {
        Http::fake();
        $this->get(route('customer-pricelists.index'))->assertRedirect(route('login'));

        foreach ([Role::Viewer, Role::ItAdmin] as $role) {
            $user = User::factory()->create();
            $user->assignRole($role->value);

            $this->actingAs($user)->get(route('customer-pricelists.index'))->assertForbidden();
            $this->actingAs($user)->get(route('customer-pricelists.show', CoreCustomerPricelist::ID))->assertForbidden();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function prices_are_listed_and_paged(): void
    {
        Http::fake([self::BASE.'*' => Http::response(CoreCustomerPricelist::listResponse(count: 45))]);

        $this->actingAs($this->operator())
            ->get(route('customer-pricelists.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('customer-pricelists/index')
                ->has('entries', 1)
                ->where('entries.0.id', CoreCustomerPricelist::ID)
                ->where('entries.0.customerName', 'PT Serlok Mulyosari')
                ->where('entries.0.productName', 'Nata de Coco')
                ->where('entries.0.unit', 'PCS')
                ->where('entries.0.price', 12500.5)
                ->where('pagination.count', 45)
                ->where('pagination.lastPage', 3)
                ->where('filters', ['page' => 1, 'limit' => 20]));

        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === self::BASE.'?page=1&limit=20');

        $this->assertSame('customer-pricelist.list', IntegrationLog::query()->sole()->operation);
    }

    #[Test]
    public function customer_and_product_filter_upstream(): void
    {
        Http::fake([self::BASE.'*' => Http::response(CoreCustomerPricelist::listResponse(page: 2))]);

        $this->actingAs($this->operator())
            ->get(route('customer-pricelists.index', ['page' => 2, 'customer' => ' serlok ', 'product' => 'nata']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters', ['page' => 2, 'limit' => 20, 'customer' => 'serlok', 'product' => 'nata']));

        Http::assertSent(fn (Request $request) => $request->url()
            === self::BASE.'?page=2&limit=20&customerName=serlok&productName=nata');
    }

    #[Test]
    public function empty_filters_are_not_sent(): void
    {
        Http::fake([self::BASE.'*' => Http::response(CoreCustomerPricelist::listResponse())]);

        $this->actingAs($this->operator())
            ->get(route('customer-pricelists.index', ['customer' => '', 'product' => '  ']))
            ->assertOk();

        Http::assertSent(fn (Request $request) => $request->url() === self::BASE.'?page=1&limit=20');
    }

    #[Test]
    public function bad_filters_are_refused_before_reaching_the_esb(): void
    {
        Http::fake();

        $this->actingAs($this->operator())
            ->get(route('customer-pricelists.index', [
                'page' => 0,
                'limit' => 101,
                'customer' => str_repeat('x', 256),
                'product' => str_repeat('x', 256),
            ]))
            ->assertSessionHasErrors(['page', 'limit', 'customer', 'product']);

        Http::assertNothingSent();
    }

    #[Test]
    public function the_detail_is_read_by_id(): void
    {
        $url = self::BASE.'/'.CoreCustomerPricelist::ID;
        Http::fake([$url => Http::response(CoreCustomerPricelist::detailResponse())]);

        $this->actingAs($this->operator())
            ->get(route('customer-pricelists.show', CoreCustomerPricelist::ID))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('customer-pricelists/show')
                ->where('pricelist.id', CoreCustomerPricelist::ID)
                ->where('pricelist.customerName', 'PT Serlok Mulyosari')
                ->where('pricelist.productDetailId', 1051)
                ->where('pricelist.currencyName', 'IDR')
                ->where('pricelist.createdBy', 'admin'));

        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->url() === $url);

        $this->assertSame('customer-pricelist.view', IntegrationLog::query()->sole()->operation);
    }

    #[Test]
    public function an_unknown_id_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreCustomerPricelist::notFoundResponse('/customer-pricelist/999'), 400)]);

        $this->actingAs($this->operator())
            ->get(route('customer-pricelists.show', 999))
            ->assertNotFound();

        Http::assertSentCount(1);
    }

    #[Test]
    public function a_successful_response_without_a_record_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreCustomerPricelist::detailResponse(['productDetailID' => 0]))]);

        $this->actingAs($this->operator())
            ->get(route('customer-pricelists.show', CoreCustomerPricelist::ID))
            ->assertNotFound();
    }

    #[Test]
    public function an_id_that_is_not_a_positive_number_never_reaches_the_esb(): void
    {
        Http::fake();
        $base = parse_url(route('customer-pricelists.index'), PHP_URL_PATH);

        // "check", "export", "import", "pull" and "push" are vendor paths.
        foreach (['abc', '0', '-1', 'check', 'push', rawurlencode('1/2'), str_repeat('9', 11)] as $id) {
            $this->actingAs($this->operator())->get($base.'/'.$id)->assertNotFound();
        }

        Http::assertNothingSent();
    }
}
