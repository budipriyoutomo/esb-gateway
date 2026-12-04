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
use Tests\Fixtures\CoreIntercash;

/**
 * Create / update of an intercash transfer ([ESB-068], S3): esb.invoke +
 * intercash.manage, the vendor schema and the gateway's own rules (other
 * account than the source, amount above 0, other expenses with their
 * account) checked before anything is sent, exactly one attempt, the ERP's
 * field errors back on the form (ADR-021), an unconfirmed write audited with
 * its correlation id. Totals are the ERP's: the gateway converts nothing.
 */
class IntercashFormTest extends FinanceTestCase
{
    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/intercash';

    private function manager(): User
    {
        return $this->userWithRole(Role::IntegrationOperator, 'intercash.manage');
    }

    /**
     * @return array<string, mixed>
     */
    private function input(): array
    {
        return [
            'date' => '2026-11-01',
            'sourceBranchId' => 3,
            'sourceAccount' => '1101',
            'sourceCurrencyId' => 1,
            'sourceRate' => 1,
            'destinationBranchId' => 5,
            'destinationAccount' => '1102',
            'destinationCurrencyId' => 1,
            'destinationRate' => 1,
            'amount' => 2500000.5,
            'otherExpenses' => 10000,
            'otherExpensesAccount' => '6201',
            'notes' => 'Setor kas kecil',
        ];
    }

    /**
     * @param  array<string, mixed>|null  $write
     */
    private function fakeUpstream(?array $write = null, int $writeStatus = 200): void
    {
        Http::fake(function (Request $request) use ($write, $writeStatus) {
            if ($request->method() === 'GET') {
                return Http::response(CoreIntercash::detail());
            }

            return Http::response($write ?? CoreIntercash::write(result: ['intercashNum' => CoreIntercash::NUMBER]), $writeStatus);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function store(array $input, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())->post(route('intercash.store'), $input);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function update(array $input, ?User $user = null, string $number = CoreIntercash::NUMBER): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())->put(route('intercash.update', $number), $input);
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

        $approver = $this->userWithRole(Role::IntegrationOperator, 'intercash.approve', 'receipts.manage');
        $withoutInvoke = $this->userWithRole(Role::Viewer, 'intercash.manage');

        foreach ([$approver, $withoutInvoke] as $user) {
            $this->actingAs($user)->get(route('intercash.create'))->assertForbidden();
            $this->actingAs($user)->get(route('intercash.edit', CoreIntercash::NUMBER))->assertForbidden();
            $this->store($this->input(), $user)->assertForbidden();
            $this->update($this->input(), $user)->assertForbidden();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_create_form_needs_no_erp_call(): void
    {
        Http::fake();

        $this->actingAs($this->manager())->get(route('intercash.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('intercash/form')
                ->where('transfer', null));

        Http::assertNothingSent();
    }

    #[Test]
    public function a_manager_can_create_a_transfer(): void
    {
        $this->fakeUpstream();
        $manager = $this->manager();

        $this->store($this->input(), $manager)
            ->assertRedirect(route('intercash.show', CoreIntercash::NUMBER))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $writes = $this->writesSent();
        $this->assertCount(1, $writes);
        $this->assertSame('POST', $writes[0]->method());
        $this->assertSame(self::UPSTREAM, $writes[0]->url());
        $this->assertSame([
            'intercashDate' => '2026-11-01',
            'sourceBranchID' => 3,
            'sourceCoaNo' => '1101',
            'sourceCurrencyID' => 1,
            'sourceRate' => 1,
            'destinationBranchID' => 5,
            'destinationCoaNo' => '1102',
            'destinationCurrencyID' => 1,
            'destinationRate' => 1,
            'amount' => 2500000.5,
            'otherExpenses' => 10000,
            'otherExpensesCoaNo' => '6201',
            'additionalInfo' => 'Setor kas kecil',
        ], $writes[0]->data());

        $audit = AuditLog::query()->sole();
        $this->assertSame('intercash.created', $audit->action);
        $this->assertSame($manager->id, $audit->actor_id);
        $this->assertSame(CoreIntercash::NUMBER, $audit->metadata['number']);
        $this->assertSame(3, $audit->metadata['source_branch_id']);
        $this->assertSame(5, $audit->metadata['destination_branch_id']);
        $this->assertStringNotContainsString('2500000', (string) json_encode($audit->metadata));
    }

    #[Test]
    public function a_transfer_without_other_expenses_or_notes_leaves_them_out(): void
    {
        $this->fakeUpstream();

        $this->store([...$this->input(), 'otherExpenses' => null, 'otherExpensesAccount' => null, 'notes' => ''])
            ->assertRedirect(route('intercash.show', CoreIntercash::NUMBER));

        $data = $this->writesSent()[0]->data();
        $this->assertArrayNotHasKey('otherExpenses', $data);
        $this->assertArrayNotHasKey('otherExpensesCoaNo', $data);
        $this->assertArrayNotHasKey('additionalInfo', $data);
    }

    #[Test]
    public function the_rules_are_checked_before_the_call(): void
    {
        Http::fake();

        $input = $this->input();

        foreach ([
            'date' => [...$input, 'date' => '01/11/2026'],
            'sourceBranchId' => [...$input, 'sourceBranchId' => null],
            'sourceAccount' => [...$input, 'sourceAccount' => str_repeat('1', 21)],
            'sourceCurrencyId' => [...$input, 'sourceCurrencyId' => null],
            'sourceRate' => [...$input, 'sourceRate' => 0],
            'destinationBranchId' => [...$input, 'destinationBranchId' => 0],
            'destinationAccount' => [...$input, 'destinationAccount' => '1101'],
            'destinationCurrencyId' => [...$input, 'destinationCurrencyId' => null],
            'destinationRate' => [...$input, 'destinationRate' => -1],
            'amount' => [...$input, 'amount' => 0],
            'otherExpensesAccount' => [...$input, 'otherExpensesAccount' => null],
            'otherExpenses' => [...$input, 'otherExpenses' => null],
            'notes' => [...$input, 'notes' => str_repeat('x', 1001)],
        ] as $field => $bad) {
            $this->store($bad)->assertSessionHasErrors($field);
        }

        $this->store([...$input, 'otherExpenses' => -5])->assertSessionHasErrors('otherExpenses');

        Http::assertNothingSent();
    }

    #[Test]
    public function the_erps_field_errors_land_on_the_form(): void
    {
        $this->fakeUpstream([...CoreIntercash::write('EC03100003', 'Validation Error', 'fail'), 'errors' => [
            ['attribute' => 'sourceCoaNo', 'field' => 'sourceCoaNo', 'code' => 'EC03100003', 'message' => 'Source COA does not exist.'],
            ['attribute' => 'intercashDate', 'field' => 'intercashDate', 'code' => 'EC03100003', 'message' => 'The period is closed.'],
        ]], 400);

        $this->store($this->input())
            ->assertSessionHasErrors(['sourceAccount' => 'Source COA does not exist.', 'date' => 'The period is closed.']);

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

        $this->store($this->input())
            ->assertRedirect(route('intercash.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(1, $attempts);

        $audit = AuditLog::query()->sole();
        $this->assertSame('intercash.write-unconfirmed', $audit->action);
        $this->assertSame('create', $audit->metadata['operation']);
        $this->assertNotEmpty($audit->metadata['correlation_id']);
    }

    #[Test]
    public function one_create_per_person_at_a_time(): void
    {
        Http::fake();

        $manager = $this->manager();
        $lock = Cache::lock('intercash-create:'.$manager->id, 60);
        $lock->get();

        try {
            $this->store($this->input(), $manager)
                ->assertSessionHas('inertia.flash_data.toast.type', 'warning');
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_edit_form_reads_the_transfer(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->manager())->get(route('intercash.edit', CoreIntercash::NUMBER))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('intercash/form')
                ->where('transfer.number', CoreIntercash::NUMBER)
                ->where('transfer.sourceAccountName', 'Kas Kemang'));
    }

    #[Test]
    public function editing_an_unknown_or_unusable_number_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreIntercash::notFoundResponse(CoreIntercash::PATH.'/'.CoreIntercash::NUMBER), 400)]);

        $this->actingAs($this->manager())->get(route('intercash.edit', CoreIntercash::NUMBER))->assertNotFound();
        $this->actingAs($this->manager())->get('/intercash/export/edit')->assertNotFound();
        $this->update($this->input(), number: 'export')->assertNotFound();
    }

    #[Test]
    public function a_manager_can_update_and_cleared_fields_are_sent_cleared(): void
    {
        $this->fakeUpstream();

        $this->update([...$this->input(), 'otherExpenses' => null, 'otherExpensesAccount' => null, 'notes' => ''])
            ->assertRedirect(route('intercash.show', CoreIntercash::NUMBER))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $writes = $this->writesSent();
        $this->assertCount(1, $writes);
        $this->assertSame('PUT', $writes[0]->method());
        $this->assertSame(self::UPSTREAM.'/'.CoreIntercash::NUMBER, $writes[0]->url());
        $this->assertSame(0, $writes[0]->data()['otherExpenses']);
        $this->assertArrayNotHasKey('otherExpensesCoaNo', $writes[0]->data());
        $this->assertSame('', $writes[0]->data()['additionalInfo']);

        $audit = AuditLog::query()->sole();
        $this->assertSame('intercash.updated', $audit->action);
        $this->assertSame(CoreIntercash::NUMBER, $audit->metadata['number']);
    }

    #[Test]
    public function an_update_is_sent_once_even_when_unconfirmed(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->update($this->input())
            ->assertRedirect(route('intercash.show', CoreIntercash::NUMBER))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(1, $attempts);
        $this->assertSame('update', AuditLog::query()->sole()->metadata['operation']);
    }

    #[Test]
    public function an_update_shares_the_transfers_write_lock(): void
    {
        Http::fake();

        $lock = Cache::lock('intercash-write:'.CoreIntercash::NUMBER, 60);
        $lock->get();

        try {
            $this->update($this->input())->assertSessionHas('inertia.flash_data.toast.type', 'warning');
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();
    }
}
