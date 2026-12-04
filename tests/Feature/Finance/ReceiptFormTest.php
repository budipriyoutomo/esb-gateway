<?php

namespace Tests\Feature\Finance;

use App\Authorization\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreReceipt;

/**
 * Create / update of a receipt ([ESB-064], S3): esb.invoke +
 * receipts.manage, the vendor schema checked before anything is sent
 * (cash: the cash / bank account, no credit term or reference; credit: the
 * customer and the credit term, no cash account), exactly one attempt, the
 * ERP's field errors back on the form (ADR-021), an unconfirmed write
 * audited with its correlation id. No total is sent: it is the ERP's. The
 * Cash received form is the same form locked to cash.
 */
class ReceiptFormTest extends FinanceTestCase
{
    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/receipt';

    private function manager(): User
    {
        return $this->userWithRole(Role::IntegrationOperator, 'receipts.manage');
    }

    /**
     * @return array<string, mixed>
     */
    private function creditInput(): array
    {
        return [
            'date' => '2026-11-01',
            'branchId' => 3,
            'paymentId' => 2,
            'currencyId' => 1,
            'rate' => 1,
            'customerId' => 41,
            'creditTermDays' => 30,
            'reference' => 'INV-CUST-77',
            'notes' => 'Jual minyak goreng bekas',
            'lines' => [
                ['branchId' => 3, 'coaNo' => '7101', 'description' => 'Minyak bekas 100 liter', 'amount' => 1000000.5],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cashInput(): array
    {
        return [
            'date' => '2026-11-01',
            'branchId' => 3,
            'paymentId' => 1,
            'currencyId' => 1,
            'rate' => 1,
            'cashAccount' => '1101',
            'notes' => '',
            'lines' => [
                ['branchId' => 3, 'coaNo' => '7101', 'description' => 'Minyak bekas', 'amount' => 250000],
                ['branchId' => 5, 'coaNo' => '7102', 'description' => 'Sewa rak', 'amount' => 100000],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $write
     */
    private function fakeUpstream(?array $write = null, int $writeStatus = 200): void
    {
        Http::fake(function (Request $request) use ($write, $writeStatus) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_ends_with($path, '/branch')) {
                return Http::response(CoreReceipt::branches());
            }

            if ($request->method() === 'GET') {
                return Http::response(CoreReceipt::detail());
            }

            return Http::response($write ?? CoreReceipt::write(result: ['receiptNum' => CoreReceipt::NUMBER]), $writeStatus);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function store(array $input, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())->post(route('receipts.store'), $input);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function update(array $input, ?User $user = null, string $number = CoreReceipt::NUMBER): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())->put(route('receipts.update', $number), $input);
    }

    /**
     * @return list<Request>
     */
    private function writesSent(): array
    {
        return Http::recorded(static fn (Request $request): bool => $request->method() !== 'GET')
            ->map(static fn (array $pair): Request => $pair[0])
            ->values()
            ->all();
    }

    #[Test]
    public function the_forms_need_esb_invoke_and_the_manage_permission(): void
    {
        Http::fake();

        $approver = $this->userWithRole(Role::IntegrationOperator, 'receipts.approve', 'disbursements.manage');
        $withoutInvoke = $this->userWithRole(Role::Viewer, 'receipts.manage');

        foreach ([$approver, $withoutInvoke] as $user) {
            $this->actingAs($user)->get(route('receipts.create'))->assertForbidden();
            $this->actingAs($user)->get(route('cash-received.create'))->assertForbidden();
            $this->actingAs($user)->get(route('receipts.edit', CoreReceipt::NUMBER))->assertForbidden();
            $this->store($this->creditInput(), $user)->assertForbidden();
            $this->update($this->creditInput(), $user)->assertForbidden();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_create_forms_need_no_erp_call_and_cash_received_is_locked_to_cash(): void
    {
        Http::fake();

        $this->actingAs($this->manager())->get(route('receipts.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('receipts/form')
                ->where('receipt', null)
                ->where('cashOnly', false)
                ->where('branchNames', []));

        $this->actingAs($this->manager())->get(route('cash-received.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('receipts/form')
                ->where('cashOnly', true));

        Http::assertNothingSent();
    }

    #[Test]
    public function a_manager_can_create_a_credit_receipt(): void
    {
        $this->fakeUpstream();
        $manager = $this->manager();

        $this->store($this->creditInput(), $manager)
            ->assertRedirect(route('receipts.show', CoreReceipt::NUMBER))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $writes = $this->writesSent();
        $this->assertCount(1, $writes);
        $this->assertSame('POST', $writes[0]->method());
        $this->assertSame(self::UPSTREAM, $writes[0]->url());
        $this->assertSame([
            'receiptDate' => '2026-11-01',
            'branchID' => 3,
            'currencyID' => 1,
            'rate' => 1,
            'paymentID' => 2,
            'customerID' => 41,
            'creditTerm' => 30,
            'reference' => 'INV-CUST-77',
            'additionalInfo' => 'Jual minyak goreng bekas',
            'receiptDetail' => [
                ['branchID' => 3, 'coaNo' => '7101', 'description' => 'Minyak bekas 100 liter', 'amount' => 1000000.5],
            ],
        ], $writes[0]->data());

        $audit = AuditLog::query()->sole();
        $this->assertSame('receipt.created', $audit->action);
        $this->assertSame($manager->id, $audit->actor_id);
        $this->assertSame(CoreReceipt::NUMBER, $audit->metadata['number']);
        $this->assertSame('credit', $audit->metadata['payment']);
        $this->assertSame(41, $audit->metadata['customer_id']);
        $this->assertSame(1, $audit->metadata['lines']);
        $this->assertStringNotContainsString('1000000', (string) json_encode($audit->metadata));
    }

    #[Test]
    public function a_cash_receipt_sends_its_cash_account_and_no_credit_fields(): void
    {
        $this->fakeUpstream();

        $this->store([...$this->cashInput(), 'customerId' => 41])
            ->assertRedirect(route('receipts.show', CoreReceipt::NUMBER));

        $this->assertSame([
            'receiptDate' => '2026-11-01',
            'branchID' => 3,
            'currencyID' => 1,
            'rate' => 1,
            'paymentID' => 1,
            'receiptCoa' => '1101',
            'customerID' => 41,
            'receiptDetail' => [
                ['branchID' => 3, 'coaNo' => '7101', 'description' => 'Minyak bekas', 'amount' => 250000],
                ['branchID' => 5, 'coaNo' => '7102', 'description' => 'Sewa rak', 'amount' => 100000],
            ],
        ], $this->writesSent()[0]->data());
    }

    #[Test]
    public function the_vendors_rules_are_checked_before_the_call(): void
    {
        Http::fake();

        $credit = $this->creditInput();
        $cash = $this->cashInput();

        foreach ([
            'customerId' => [...$credit, 'customerId' => null],
            'creditTermDays' => [...$credit, 'creditTermDays' => null],
            'cashAccount' => [...$credit, 'cashAccount' => '1101'],
        ] as $field => $input) {
            $this->store($input)->assertSessionHasErrors($field);
        }

        foreach ([
            'cashAccount' => [...$cash, 'cashAccount' => null],
            'creditTermDays' => [...$cash, 'creditTermDays' => 30],
            'reference' => [...$cash, 'reference' => 'X'],
        ] as $field => $input) {
            $this->store($input)->assertSessionHasErrors($field);
        }

        $this->store([...$credit, 'creditTermDays' => 0])->assertSessionHasErrors('creditTermDays');
        $this->store([...$credit, 'creditTermDays' => 100000])->assertSessionHasErrors('creditTermDays');
        $this->store([...$credit, 'reference' => str_repeat('x', 101)])->assertSessionHasErrors('reference');
        $this->store([...$credit, 'notes' => str_repeat('x', 1001)])->assertSessionHasErrors('notes');
        $this->store([...$credit, 'rate' => 0])->assertSessionHasErrors('rate');
        $this->store([...$credit, 'paymentId' => 3])->assertSessionHasErrors('paymentId');
        $this->store([...$credit, 'date' => '01/11/2026'])->assertSessionHasErrors('date');
        $this->store([...$credit, 'lines' => []])->assertSessionHasErrors('lines');
        $this->store([...$credit, 'lines' => [['branchId' => 3, 'coaNo' => '7101', 'description' => 'x', 'amount' => 0]]])
            ->assertSessionHasErrors('lines.0.amount');
        $this->store([...$credit, 'lines' => [['branchId' => 3, 'coaNo' => '7101', 'description' => str_repeat('x', 101), 'amount' => 1]]])
            ->assertSessionHasErrors('lines.0.description');
        $this->store([...$credit, 'lines' => [['coaNo' => '7101', 'description' => 'x', 'amount' => 1]]])
            ->assertSessionHasErrors('lines.0.branchId');

        Http::assertNothingSent();
    }

    #[Test]
    public function the_erps_field_errors_land_on_the_form(): void
    {
        $this->fakeUpstream([...CoreReceipt::write('EC03100003', 'Validation Error', 'fail'), 'errors' => [
            ['attribute' => 'receiptCoa', 'field' => 'receiptCoa', 'code' => 'EC03100003', 'message' => 'Receipt COA does not exist.'],
            ['attribute' => 'receiptDate', 'field' => 'receiptDate', 'code' => 'EC03100003', 'message' => 'The period is closed.'],
        ]], 400);

        $this->store($this->cashInput())
            ->assertSessionHasErrors(['cashAccount' => 'Receipt COA does not exist.', 'date' => 'The period is closed.']);

        $this->assertCount(1, $this->writesSent());
        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function an_unconfirmed_create_is_audited_once_and_lands_on_the_list(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->store($this->creditInput())
            ->assertRedirect(route('receipts.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(1, $attempts);

        $audit = AuditLog::query()->sole();
        $this->assertSame('receipt.write-unconfirmed', $audit->action);
        $this->assertSame('create', $audit->metadata['operation']);
        $this->assertNotEmpty($audit->metadata['correlation_id']);
    }

    #[Test]
    public function one_create_per_person_at_a_time(): void
    {
        Http::fake();

        $manager = $this->manager();
        $lock = Cache::lock('receipt-create:'.$manager->id, 60);
        $lock->get();

        try {
            $this->store($this->creditInput(), $manager)
                ->assertSessionHas('inertia.flash_data.toast.type', 'warning');
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_edit_form_reads_the_receipt_and_its_branch_names(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->manager())->get(route('receipts.edit', CoreReceipt::NUMBER))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('receipts/form')
                ->where('receipt.number', CoreReceipt::NUMBER)
                ->where('cashOnly', false)
                ->where('branchNames', [3 => 'Outlet Kemang', 5 => 'Outlet Senopati']));
    }

    #[Test]
    public function editing_an_unknown_or_unusable_number_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreReceipt::notFoundResponse(CoreReceipt::PATH.'/'.CoreReceipt::NUMBER), 400)]);

        $this->actingAs($this->manager())->get(route('receipts.edit', CoreReceipt::NUMBER))->assertNotFound();
        $this->actingAs($this->manager())->get('/receipts/import/edit')->assertNotFound();
        $this->update($this->creditInput(), number: 'import')->assertNotFound();
    }

    #[Test]
    public function a_manager_can_update_and_cleared_texts_are_sent_empty(): void
    {
        $this->fakeUpstream(CoreReceipt::write(result: ['receiptNum' => CoreReceipt::NUMBER]));
        $manager = $this->manager();

        $this->update([...$this->creditInput(), 'reference' => '', 'notes' => ''], $manager)
            ->assertRedirect(route('receipts.show', CoreReceipt::NUMBER))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $writes = $this->writesSent();
        $this->assertCount(1, $writes);
        $this->assertSame('PUT', $writes[0]->method());
        $this->assertSame(self::UPSTREAM.'/'.CoreReceipt::NUMBER, $writes[0]->url());
        $this->assertSame('', $writes[0]->data()['reference']);
        $this->assertSame('', $writes[0]->data()['additionalInfo']);

        $audit = AuditLog::query()->sole();
        $this->assertSame('receipt.updated', $audit->action);
        $this->assertSame(CoreReceipt::NUMBER, $audit->metadata['number']);
    }

    #[Test]
    public function a_cash_update_never_sends_a_reference(): void
    {
        $this->fakeUpstream(CoreReceipt::write(result: ['receiptNum' => CoreReceipt::NUMBER]));

        $this->update($this->cashInput())->assertRedirect(route('receipts.show', CoreReceipt::NUMBER));

        $data = $this->writesSent()[0]->data();
        $this->assertArrayNotHasKey('reference', $data);
        $this->assertArrayNotHasKey('creditTerm', $data);
        $this->assertSame('', $data['additionalInfo']);
    }

    #[Test]
    public function an_update_is_sent_once_even_when_unconfirmed(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->update($this->creditInput())
            ->assertRedirect(route('receipts.show', CoreReceipt::NUMBER))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(1, $attempts);
        $this->assertSame('update', AuditLog::query()->sole()->metadata['operation']);
    }

    #[Test]
    public function an_update_shares_the_receipts_write_lock(): void
    {
        Http::fake();

        $lock = Cache::lock('receipt-write:'.CoreReceipt::NUMBER, 60);
        $lock->get();

        try {
            $this->update($this->creditInput())->assertSessionHas('inertia.flash_data.toast.type', 'warning');
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();
    }
}
