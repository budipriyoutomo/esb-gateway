<?php

namespace Tests\Feature\CustomerPricelists;

use App\Authorization\Role;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreCustomerPricelist;
use Tests\TestCase;

/**
 * Creating customer prices and editing one ([ESB-070], S3):
 * POST /customer-pricelist takes several products (formDetail[]),
 * PATCH /customer-pricelist/{id} changes one row. customer-pricelists.manage.
 */
class CustomerPricelistFormTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URL = 'https://stg7.esb.co.id/core-int';

    private const ID = CoreCustomerPricelist::ID;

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

    private function manager(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::SuperAdmin->value);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return [
            'customerId' => 7,
            'customerName' => 'PT Serlok Mulyosari',
            'currencyId' => 1,
            'priceDate' => '2026-11-01',
            'expireDate' => '2026-12-31',
            'lines' => [
                ['productDetailId' => 1051, 'price' => 12500.5],
                ['productDetailId' => 1052, 'price' => 0],
            ],
            ...$overrides,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ok(mixed $result = null): array
    {
        return ['status' => 'ok', 'code' => 'EC03100000', 'message' => 'OK', 'result' => $result, 'errors' => null];
    }

    #[Test]
    public function creating_and_editing_need_customer_pricelists_manage(): void
    {
        Http::fake();
        $operator = User::factory()->create();
        $operator->assignRole(Role::IntegrationOperator->value);
        $this->actingAs($operator);

        $this->get(route('customer-pricelists.create'))->assertForbidden();
        $this->post(route('customer-pricelists.store'), $this->input())->assertForbidden();
        $this->get(route('customer-pricelists.edit', self::ID))->assertForbidden();
        $this->put(route('customer-pricelists.update', self::ID), $this->input(['lines' => [['productDetailId' => 1051, 'price' => 1]]]))->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function the_create_page_is_an_empty_form(): void
    {
        Http::fake();

        $this->actingAs($this->manager())
            ->get(route('customer-pricelists.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('customer-pricelists/form')
                ->where('pricelist', null));

        Http::assertNothingSent();
    }

    #[Test]
    public function the_edit_page_carries_what_the_update_must_send_back(): void
    {
        Http::fake(['*' => Http::response(CoreCustomerPricelist::detailResponse())]);

        $this->actingAs($this->manager())
            ->get(route('customer-pricelists.edit', self::ID))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('customer-pricelists/form')
                ->where('pricelist.id', self::ID)
                ->where('pricelist.customerId', 7)
                ->where('pricelist.currencyId', 1)
                ->where('pricelist.productDetailId', 1051));
    }

    #[Test]
    public function editing_an_unknown_price_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreCustomerPricelist::notFoundResponse('/customer-pricelist/'.self::ID), 400)]);

        $this->actingAs($this->manager())
            ->get(route('customer-pricelists.edit', self::ID))
            ->assertNotFound();
    }

    #[Test]
    public function a_create_is_sent_once_with_every_line_and_audited(): void
    {
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = [$request->method().' '.$request->url(), $request->data()];

            return Http::response($this->ok());
        });

        $this->actingAs($this->manager())
            ->post(route('customer-pricelists.store'), $this->input())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('customer-pricelists.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success')
            ->assertSessionHas('inertia.flash_data.toast.message', 'Customer pricelist for PT Serlok Mulyosari was created.');

        $this->assertSame([['POST '.self::BASE_URL.'/customer-pricelist', [
            'customerID' => 7,
            'currencyID' => 1,
            'priceDate' => '2026-11-01T00:00:00Z',
            'expireDate' => '2026-12-31T00:00:00Z',
            'formDetail' => [
                ['productDetailID' => 1051, 'price' => 12500.5],
                ['productDetailID' => 1052, 'price' => 0],
            ],
        ]]], $sent);

        $audit = AuditLog::query()->sole();
        $this->assertSame('customer-pricelist.created', $audit->action);
        $this->assertSame('for PT Serlok Mulyosari', $audit->metadata['name']);
        $this->assertSame(7, $audit->metadata['customer_id']);
        $this->assertSame(2, $audit->metadata['lines']);
    }

    #[Test]
    public function an_update_patches_its_one_row_and_is_audited(): void
    {
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = [$request->method().' '.$request->url(), $request->data()];

            return Http::response($this->ok());
        });

        $this->actingAs($this->manager())
            ->put(route('customer-pricelists.update', self::ID), $this->input(['lines' => [['productDetailId' => 1051, 'price' => 13000]]]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('customer-pricelists.show', self::ID))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $this->assertSame([['PATCH '.self::BASE_URL.'/customer-pricelist/'.self::ID, [
            'customerID' => 7,
            'currencyID' => 1,
            'priceDate' => '2026-11-01',
            'expireDate' => '2026-12-31',
            'productDetailID' => 1051,
            'price' => 13000,
        ]]], $sent);

        $audit = AuditLog::query()->sole();
        $this->assertSame('customer-pricelist.updated', $audit->action);
        $this->assertSame(self::ID, $audit->metadata['id']);
    }

    #[Test]
    public function an_update_takes_exactly_one_line(): void
    {
        Http::fake();

        $this->actingAs($this->manager())
            ->from(route('customer-pricelists.edit', self::ID))
            ->put(route('customer-pricelists.update', self::ID), $this->input())
            ->assertSessionHasErrors('lines');

        Http::assertNothingSent();
    }

    #[Test]
    public function an_invalid_form_never_reaches_the_esb(): void
    {
        Http::fake();
        $this->actingAs($this->manager());

        foreach ([
            [['customerId' => null], 'customerId'],
            [['currencyId' => 0], 'currencyId'],
            [['priceDate' => '01/11/2026'], 'priceDate'],
            [['expireDate' => ''], 'expireDate'],
            [['expireDate' => '2026-10-31'], 'expireDate'],
            [['lines' => []], 'lines'],
            [['lines' => [['productDetailId' => 1051, 'price' => -1]]], 'lines.0.price'],
            [['lines' => [['productDetailId' => 1051, 'price' => 1.23456]]], 'lines.0.price'],
            [['lines' => [['productDetailId' => 1051, 'price' => null]]], 'lines.0.price'],
            [['lines' => [['productDetailId' => 1051, 'price' => 1], ['productDetailId' => 1051, 'price' => 2]]], 'lines.0.productDetailId'],
        ] as [$overrides, $field]) {
            $this->from(route('customer-pricelists.create'))
                ->post(route('customer-pricelists.store'), $this->input($overrides))
                ->assertRedirect(route('customer-pricelists.create'))
                ->assertSessionHasErrors($field);
        }

        Http::assertNothingSent();
        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function the_erps_field_errors_land_on_the_form(): void
    {
        Http::fake(['*' => Http::response([
            'status' => 'fail',
            'code' => 'EC03100003',
            'message' => 'Validation Error',
            'result' => null,
            'errors' => [['attribute' => 'customerID', 'code' => 'EC03100003', 'message' => 'customerID does not exist']],
        ], 400)]);

        $this->actingAs($this->manager())
            ->from(route('customer-pricelists.create'))
            ->post(route('customer-pricelists.store'), $this->input())
            ->assertRedirect(route('customer-pricelists.create'))
            ->assertSessionHasErrors(['customerId' => 'customerID does not exist']);

        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function a_timed_out_create_is_not_retried_and_is_audited_as_unconfirmed(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->actingAs($this->manager())
            ->post(route('customer-pricelists.store'), $this->input())
            ->assertRedirect(route('customer-pricelists.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(1, $attempts);
        $audit = AuditLog::query()->sole();
        $this->assertSame('customer-pricelist.write-unconfirmed', $audit->action);
        $this->assertSame('create', $audit->metadata['operation']);
        $this->assertNotEmpty($audit->metadata['correlation_id']);
    }
}
