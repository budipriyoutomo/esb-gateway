<?php

namespace Tests\Feature\Sales;

use App\Authorization\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreSimpleSale;

/**
 * Create / update of a simple sale ([ESB-060], S3): esb.invoke +
 * simple-sales.manage, the vendor schema checked before anything is sent,
 * exactly one attempt, no totals or taxes computed by the gateway, the ERP's
 * field errors back on the form (ADR-021), an unconfirmed write audited with
 * its correlation id.
 */
class SimpleSaleFormTest extends SalesTestCase
{
    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/sales/simple-product-sales';

    private function manager(): User
    {
        $user = $this->operator();
        $user->givePermissionTo('simple-sales.manage');

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return [
            'typeId' => 1,
            'paymentId' => 2,
            'date' => '2026-11-01',
            'branchId' => 3,
            'locationId' => 11,
            'customerId' => 41,
            'customerBranchId' => 7,
            'customerAddress' => 'Jl. Kemang Raya 10',
            'salesRepId' => 5,
            'currencyId' => 1,
            'rate' => 1,
            'dueDays' => 30,
            'cashAccount' => null,
            'vatInvoiceNumber' => '010.000-26.00000001',
            'externalNumber' => 'PO-CUST-77',
            'footNote' => 'Terima kasih',
            'notes' => 'Pesanan katering',
            'lines' => [
                ['id' => null, 'productDetailId' => 2001, 'qty' => 100, 'price' => 15000, 'discount' => 10000, 'discountPercent' => null, 'taxId' => 2, 'luxury' => false, 'notes' => 'Kotak besar'],
                ['id' => null, 'productDetailId' => 2002, 'qty' => 1.5, 'price' => 25000, 'discount' => null, 'discountPercent' => 5, 'taxId' => null, 'luxury' => true, 'notes' => null],
            ],
            'costs' => [
                ['id' => null, 'accountNumber' => '6101', 'amount' => 150000, 'notes' => 'Ongkir'],
            ],
            ...$overrides,
        ];
    }

    /**
     * The body the ERP should receive for input(), without the per-write
     * differences.
     *
     * @return array<string, mixed>
     */
    private static function erpBody(): array
    {
        return [
            'simpleProductSalesDate' => '2026-11-01',
            'productSalesTypeID' => 1,
            'branchID' => 3,
            'locationID' => 11,
            'customerID' => 41,
            'customerBranchID' => 7,
            'salesRepID' => 5,
            'paymentID' => 2,
            'dueDate' => 30,
            'currencyID' => 1,
            'rate' => 1,
            'customerAddress' => 'Jl. Kemang Raya 10',
            'vatInvoiceNum' => '010.000-26.00000001',
            'externalSalesNumber' => 'PO-CUST-77',
            'footNote' => 'Terima kasih',
            'additionalInfo' => 'Pesanan katering',
            'simpleProductSalesDetails' => [
                ['productDetailID' => 2001, 'qty' => 100, 'price' => 15000, 'discount' => 10000, 'taxID' => 2, 'flagLuxuryItem' => 0, 'notes' => 'Kotak besar'],
                ['productDetailID' => 2002, 'qty' => 1.5, 'price' => 25000, 'discountPercent' => 5, 'flagLuxuryItem' => 1],
            ],
            'simpleProductSalesCosts' => [
                ['coaNo' => '6101', 'amount' => 150000, 'notes' => 'Ongkir'],
            ],
        ];
    }

    /**
     * Answer the detail on GET and $write on anything else.
     *
     * @param  array<string, mixed>|null  $write
     * @param  array<string, mixed>  $detail
     */
    private function fakeUpstream(?array $write = null, int $writeStatus = 200, array $detail = []): void
    {
        Http::fake(fn (Request $request) => $request->method() === 'GET'
            ? Http::response(CoreSimpleSale::detail($detail))
            : Http::response($write ?? CoreSimpleSale::write(), $writeStatus));
    }

    /**
     * @return array<string, mixed>
     */
    private function created(): array
    {
        return CoreSimpleSale::write(result: ['simpleProductSalesNum' => CoreSimpleSale::NUMBER]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function store(array $input, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())->post(route('simple-sales.store'), $input);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function update(array $input, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())->put(route('simple-sales.update', CoreSimpleSale::NUMBER), $input);
    }

    private function showRoute(): string
    {
        return route('simple-sales.show', CoreSimpleSale::NUMBER);
    }

    // ---------------------------------------------------------------- access

    #[Test]
    public function the_forms_need_esb_invoke_and_the_manage_permission(): void
    {
        Http::fake();

        $approver = $this->userWithRole(Role::IntegrationOperator, 'simple-sales.approve');
        $withoutInvoke = $this->userWithRole(Role::Viewer, 'simple-sales.manage');

        foreach ([$this->operator(), $approver, $withoutInvoke] as $user) {
            $this->actingAs($user)->get(route('simple-sales.create'))->assertForbidden();
            $this->actingAs($user)->get(route('simple-sales.edit', CoreSimpleSale::NUMBER))->assertForbidden();
            $this->store($this->input(), $user)->assertForbidden();
            $this->update($this->input(), $user)->assertForbidden();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_create_form_needs_no_erp_call(): void
    {
        Http::fake();

        $this->actingAs($this->manager())
            ->get(route('simple-sales.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('simple-sales/form')
                ->where('sale', null)
                ->where('types', [['id' => 1, 'name' => 'Goods'], ['id' => 2, 'name' => 'Services']])
                ->where('payments', [['id' => 1, 'name' => 'Cash'], ['id' => 2, 'name' => 'Credit']]));

        Http::assertNothingSent();
    }

    #[Test]
    public function the_edit_form_shows_the_sale(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->manager())
            ->get(route('simple-sales.edit', CoreSimpleSale::NUMBER))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('simple-sales/form')
                ->where('sale.number', CoreSimpleSale::NUMBER)
                ->has('sale.lines', 2));
    }

    // ---------------------------------------------------------------- create

    #[Test]
    public function a_credit_sale_is_created_without_totals_or_tax_amounts(): void
    {
        $this->fakeUpstream($this->created());

        $manager = $this->manager();

        $this->store($this->input(), $manager)
            ->assertSessionHasNoErrors()
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::UPSTREAM
            && $request->data() === self::erpBody());

        $audit = AuditLog::query()->sole();
        $this->assertSame('simple-sale.created', $audit->action);
        $this->assertSame($manager->id, $audit->actor_id);
        $this->assertSame(CoreSimpleSale::NUMBER, $audit->metadata['number']);
        $this->assertSame(41, $audit->metadata['customer_id']);
        $this->assertSame('credit', $audit->metadata['payment']);
        $this->assertSame(2, $audit->metadata['lines']);
        $this->assertSame(1, $audit->metadata['costs']);
        $this->assertArrayNotHasKey('total', $audit->metadata);
    }

    #[Test]
    public function a_cash_sale_sends_its_cash_account_and_optional_fields_left_out(): void
    {
        $this->fakeUpstream($this->created());

        $this->store($this->input([
            'paymentId' => 1,
            'cashAccount' => '1101',
            'customerBranchId' => null,
            'salesRepId' => null,
            'dueDays' => null,
            'customerAddress' => '',
            'vatInvoiceNumber' => null,
            'externalNumber' => null,
            'footNote' => null,
            'notes' => null,
            'costs' => [],
        ]))->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->data() === [
            'simpleProductSalesDate' => '2026-11-01',
            'productSalesTypeID' => 1,
            'branchID' => 3,
            'locationID' => 11,
            'customerID' => 41,
            'paymentID' => 1,
            'coaNo' => '1101',
            'currencyID' => 1,
            'rate' => 1,
            'simpleProductSalesDetails' => self::erpBody()['simpleProductSalesDetails'],
            'simpleProductSalesCosts' => [],
        ]);
    }

    #[Test]
    public function without_a_number_from_the_erp_the_create_lands_on_the_list(): void
    {
        $this->fakeUpstream(CoreSimpleSale::write(result: ['simpleProductSalesNum' => '']));

        $this->store($this->input())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('simple-sales.index'));

        $this->assertArrayNotHasKey('number', AuditLog::query()->sole()->metadata);
    }

    // ------------------------------------------------------------ validation

    #[Test]
    public function the_vendor_schema_is_checked_before_anything_is_sent(): void
    {
        Http::fake();

        $cases = [
            'typeId' => $this->input(['typeId' => 3]),
            'paymentId' => $this->input(['paymentId' => 0]),
            'date' => $this->input(['date' => '01/11/2026']),
            'branchId' => $this->input(['branchId' => null]),
            'locationId' => $this->input(['locationId' => 0]),
            'customerId' => $this->input(['customerId' => 'x']),
            'currencyId' => $this->input(['currencyId' => null]),
            'rate' => $this->input(['rate' => -1]),
            // A cash sale needs the account the cash goes to.
            'cashAccount' => $this->input(['paymentId' => 1, 'cashAccount' => null]),
            'customerAddress' => $this->input(['customerAddress' => str_repeat('x', 201)]),
            'notes' => $this->input(['notes' => str_repeat('x', 1001)]),
            'lines' => $this->input(['lines' => []]),
            'lines.1.productDetailId' => $this->input(['lines' => [
                ['productDetailId' => 2001, 'qty' => 1, 'price' => 1],
                ['productDetailId' => 2001, 'qty' => 1, 'price' => 1],
            ]]),
            'lines.0.qty' => $this->input(['lines' => [['productDetailId' => 2001, 'qty' => 0, 'price' => 1]]]),
            'lines.0.price' => $this->input(['lines' => [['productDetailId' => 2001, 'qty' => 1, 'price' => -1]]]),
            'lines.0.discount' => $this->input(['lines' => [['productDetailId' => 2001, 'qty' => 1, 'price' => 1, 'discount' => -5]]]),
            'lines.0.notes' => $this->input(['lines' => [['productDetailId' => 2001, 'qty' => 1, 'price' => 1, 'notes' => str_repeat('x', 101)]]]),
            'costs.0.accountNumber' => $this->input(['costs' => [['accountNumber' => '', 'amount' => 1, 'notes' => 'x']]]),
            'costs.0.amount' => $this->input(['costs' => [['accountNumber' => '6101', 'amount' => null, 'notes' => 'x']]]),
            'costs.0.notes' => $this->input(['costs' => [['accountNumber' => '6101', 'amount' => 1, 'notes' => '']]]),
        ];

        foreach ($cases as $field => $input) {
            $this->store($input)->assertSessionHasErrors($field);
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function a_credit_sale_does_not_send_a_cash_account(): void
    {
        $this->fakeUpstream($this->created());

        $this->store($this->input(['cashAccount' => '1101']))->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request): bool => ! array_key_exists('coaNo', $request->data()));
    }

    #[Test]
    public function the_erps_field_errors_land_on_the_form(): void
    {
        $this->fakeUpstream(CoreSimpleSale::validationFailure([
            ['field' => 'customerID', 'message' => 'Customer is inactive'],
            ['field' => 'coaNo', 'message' => 'Account not found'],
            ['field' => 'somethingElse', 'message' => 'Period is closed'],
        ]), 400);

        $this->store($this->input())->assertSessionHasErrors([
            'customerId' => 'Customer is inactive',
            'cashAccount' => 'Account not found',
            'form' => 'Period is closed',
        ]);

        Http::assertSentCount(1);
        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function an_unconfirmed_create_is_audited_and_lands_on_the_list(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->store($this->input())
            ->assertRedirect(route('simple-sales.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(1, $attempts);

        $audit = AuditLog::query()->sole();
        $this->assertSame('simple-sale.write-unconfirmed', $audit->action);
        $this->assertSame('create', $audit->metadata['operation']);
        $this->assertNotEmpty($audit->metadata['correlation_id']);
    }

    // ---------------------------------------------------------------- update

    #[Test]
    public function a_sale_is_replaced_with_row_ids_and_cleared_texts(): void
    {
        $this->fakeUpstream();

        $input = $this->input(['notes' => null, 'footNote' => null]);
        $input['lines'][0]['id'] = 901;
        $input['costs'][0]['id'] = 801;

        $this->update($input)
            ->assertSessionHasNoErrors()
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $expected = self::erpBody();
        $expected['simpleProductSalesNum'] = CoreSimpleSale::NUMBER;
        // "" clears a text on an edit.
        $expected['footNote'] = '';
        $expected['additionalInfo'] = '';
        $expected['simpleProductSalesDetails'][0] = ['ID' => 901, ...$expected['simpleProductSalesDetails'][0]];
        $expected['simpleProductSalesCosts'][0] = ['ID' => 801, ...$expected['simpleProductSalesCosts'][0]];

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::UPSTREAM.'/'.CoreSimpleSale::NUMBER
            && $request->data() === $expected);

        $audit = AuditLog::query()->sole();
        $this->assertSame('simple-sale.updated', $audit->action);
        $this->assertSame(CoreSimpleSale::NUMBER, $audit->metadata['number']);
    }

    #[Test]
    public function an_update_keeps_the_sales_vat_facility_the_form_does_not_edit(): void
    {
        $this->fakeUpstream(detail: [
            'simpleProductSalesVat' => ['additionalInfoID' => 3, 'facilityStampID' => 0, 'statusCode' => '01', 'transactionTypeCode' => '07'],
        ]);

        $this->update($this->input())->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->data()['simpleProductSalesVat'] === ['statusCode' => '01', 'transactionTypeCode' => '07', 'additionalInfoID' => 3]);
    }

    #[Test]
    public function editing_an_unknown_sale_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreSimpleSale::notFoundResponse(CoreSimpleSale::PATH.'/'.CoreSimpleSale::NUMBER), 400)]);

        $this->actingAs($this->manager())->get(route('simple-sales.edit', CoreSimpleSale::NUMBER))->assertNotFound();
        $this->update($this->input())->assertNotFound();

        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    }

    #[Test]
    public function an_unconfirmed_update_is_audited_and_lands_on_the_sale(): void
    {
        $attempts = 0;
        Http::fake(function (Request $request) use (&$attempts) {
            if ($request->method() === 'GET') {
                return Http::response(CoreSimpleSale::detail());
            }

            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->update($this->input())
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(1, $attempts);
        $audit = AuditLog::query()->sole();
        $this->assertSame('simple-sale.write-unconfirmed', $audit->action);
        $this->assertSame('update', $audit->metadata['operation']);
    }
}
