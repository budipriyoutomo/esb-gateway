<?php

namespace Tests\Feature\Production;

use App\Authorization\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreSimpleManufacturing;

/**
 * Create / update of a simple manufacturing entry ([ESB-056], S3), in both
 * costing variants and both types: esb.invoke + simple-manufacturing.manage,
 * the vendor schema checked before anything is sent, one detail per create,
 * exactly one attempt, the ERP's field errors back on the form (ADR-021), an
 * unconfirmed write audited with its correlation id. An edit keeps the
 * entry's own type.
 */
class SimpleManufacturingFormTest extends ProductionTestCase
{
    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/production/simple-manufacturing';

    private function manager(): User
    {
        $user = $this->operator();
        $user->givePermissionTo('simple-manufacturing.manage');

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(string $costing, int $type, array $overrides = []): array
    {
        $outputs = $type === 1
            ? [['id' => null, 'productDetailId' => 2001, 'qty' => $costing === 'actual' ? 2.5 : null, 'expiredDate' => '2026-12-01', 'weightFactor' => null]]
            : [
                ['id' => null, 'productDetailId' => 2001, 'qty' => $costing === 'actual' ? 1.5 : null, 'expiredDate' => null, 'weightFactor' => $costing === 'actual' ? 60 : null],
                ['id' => null, 'productDetailId' => 2002, 'qty' => null, 'expiredDate' => '2026-12-01', 'weightFactor' => $costing === 'actual' ? 40 : null],
            ];

        return [
            'costing' => $costing,
            'type' => $type,
            'branchId' => 3,
            'originLocationId' => 11,
            'destinationLocationId' => 12,
            'date' => '2026-11-01',
            'bomId' => 2429,
            'qty' => 2,
            'notes' => 'Produksi pagi',
            'outputs' => $outputs,
            'materials' => $costing === 'actual' && $type === 1
                ? [['id' => null, 'productDetailId' => 1051, 'qty' => 3], ['id' => null, 'productDetailId' => 1052, 'qty' => null]]
                : [],
            ...$overrides,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function erpHead(): array
    {
        return [
            'branchID' => 3,
            'originLocationID' => 11,
            'destinationLocationID' => 12,
            'simpleManufacturingDate' => '2026-11-01',
        ];
    }

    /**
     * Answer the detail (and its stock check) on GET and $write on anything else.
     *
     * @param  array<string, mixed>|null  $write
     * @param  array<string, mixed>  $detail
     */
    private function fakeUpstream(?array $write = null, int $writeStatus = 200, array $detail = []): void
    {
        Http::fake(fn (Request $request) => match (true) {
            $request->method() === 'GET' && str_contains($request->url(), '/stock-check/') => Http::response(CoreSimpleManufacturing::stockCheck(false)),
            $request->method() === 'GET' => Http::response(CoreSimpleManufacturing::detail($detail)),
            default => Http::response($write ?? CoreSimpleManufacturing::write(), $writeStatus),
        });
    }

    private function created(): array
    {
        return CoreSimpleManufacturing::write(result: ['simpleManufacturingNum' => CoreSimpleManufacturing::NUMBER]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function store(array $input, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())->post(route('simple-manufacturing.store'), $input);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function update(array $input, ?User $user = null, string $number = CoreSimpleManufacturing::NUMBER): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())->put(route('simple-manufacturing.update', $number), $input);
    }

    private function showRoute(): string
    {
        return route('simple-manufacturing.show', CoreSimpleManufacturing::NUMBER);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function assertSentOnce(string $method, string $url, array $body): void
    {
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === $method
            && $request->url() === $url
            && $request->data() === $body);
    }

    // ---------------------------------------------------------------- access

    #[Test]
    public function the_forms_need_esb_invoke_and_the_manage_permission(): void
    {
        Http::fake();

        $approver = $this->operator();
        $approver->givePermissionTo('simple-manufacturing.approve');
        $withoutInvoke = User::factory()->create();
        $withoutInvoke->assignRole(Role::Viewer->value);
        $withoutInvoke->givePermissionTo('simple-manufacturing.manage');

        foreach ([$this->operator(), $approver, $withoutInvoke] as $user) {
            $this->actingAs($user)->get(route('simple-manufacturing.create'))->assertForbidden();
            $this->actingAs($user)->get(route('simple-manufacturing.edit', CoreSimpleManufacturing::NUMBER))->assertForbidden();
            $this->store($this->input('standard', 1), $user)->assertForbidden();
            $this->update($this->input('standard', 1), $user)->assertForbidden();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_create_form_needs_no_erp_call_and_offers_the_configured_costing(): void
    {
        Http::fake();
        config()->set('esb.simple_manufacturing.costing', 'actual');

        $this->actingAs($this->manager())
            ->get(route('simple-manufacturing.create'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('simple-manufacturing/form')
                ->where('entry', null)
                ->where('defaultCosting', 'actual'));

        Http::assertNothingSent();
    }

    #[Test]
    public function an_unknown_configured_costing_falls_back_to_standard(): void
    {
        Http::fake();
        config()->set('esb.simple_manufacturing.costing', 'fifo');

        $this->actingAs($this->manager())
            ->get(route('simple-manufacturing.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('defaultCosting', 'standard'));
    }

    #[Test]
    public function the_edit_form_shows_the_entry(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->manager())
            ->get(route('simple-manufacturing.edit', CoreSimpleManufacturing::NUMBER))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('simple-manufacturing/form')
                ->where('entry.number', CoreSimpleManufacturing::NUMBER)
                ->has('entry.materials', 2));
    }

    // ---------------------------------------------------------------- create

    #[Test]
    public function a_standard_assembly_is_created_with_one_detail(): void
    {
        $this->fakeUpstream($this->created());

        $manager = $this->manager();

        $this->store($this->input('standard', 1), $manager)
            ->assertSessionHasNoErrors()
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $this->assertSentOnce('POST', self::UPSTREAM.'/assembly', [
            ...self::erpHead(),
            'simpleManufacturingDetails' => [
                ['bomID' => 2429, 'productDetailID' => 2001, 'qty' => 2, 'expiredDate' => '2026-12-01', 'additionalInfo' => 'Produksi pagi'],
            ],
        ]);

        $audit = AuditLog::query()->sole();
        $this->assertSame('simple-manufacturing.created', $audit->action);
        $this->assertSame($manager->id, $audit->actor_id);
        $this->assertSame(CoreSimpleManufacturing::NUMBER, $audit->metadata['number']);
        $this->assertSame('assembly', $audit->metadata['type']);
        $this->assertSame('standard', $audit->metadata['costing']);
        $this->assertSame(2429, $audit->metadata['bom_id']);
        $this->assertArrayNotHasKey('qty', $audit->metadata);
    }

    #[Test]
    public function an_actual_assembly_is_created_with_its_materials(): void
    {
        $this->fakeUpstream($this->created());

        $this->store($this->input('actual', 1))->assertSessionHasNoErrors()->assertRedirect($this->showRoute());

        $this->assertSentOnce('POST', self::UPSTREAM.'/assembly-actual', [
            ...self::erpHead(),
            'simpleManufacturingDetails' => [[
                'bomID' => 2429,
                'productDetailID' => 2001,
                'manufacturingQty' => 2,
                'resultQty' => 2.5,
                'expiredDate' => '2026-12-01',
                'notes' => 'Produksi pagi',
                'simpleManufacturingMaterials' => [
                    ['productDetailID' => 1051, 'totalQty' => 3],
                    ['productDetailID' => 1052],
                ],
            ]],
        ]);
    }

    #[Test]
    public function a_standard_disassembly_is_created_with_its_results(): void
    {
        $this->fakeUpstream($this->created());

        $this->store($this->input('standard', 2, ['notes' => null]))->assertSessionHasNoErrors();

        $this->assertSentOnce('POST', self::UPSTREAM.'/disassembly', [
            ...self::erpHead(),
            'simpleManufacturingDetails' => [[
                'bomID' => 2429,
                'productionOrderQty' => 2,
                'simpleManufacturingResults' => [
                    ['productDetailID' => 2001],
                    ['productDetailID' => 2002, 'expiredDate' => '2026-12-01'],
                ],
            ]],
        ]);
    }

    #[Test]
    public function an_actual_disassembly_is_created_with_weight_factors(): void
    {
        $this->fakeUpstream($this->created());

        $this->store($this->input('actual', 2))->assertSessionHasNoErrors();

        $this->assertSentOnce('POST', self::UPSTREAM.'/disassembly-actual', [
            ...self::erpHead(),
            'simpleManufacturingDetails' => [[
                'bomID' => 2429,
                'productionOrderQty' => 2,
                'notes' => 'Produksi pagi',
                'simpleManufacturingResults' => [
                    ['productDetailID' => 2001, 'totalQty' => 1.5, 'weightFactor' => 60],
                    ['productDetailID' => 2002, 'expiredDate' => '2026-12-01', 'weightFactor' => 40],
                ],
            ]],
        ]);
    }

    #[Test]
    public function without_a_number_from_the_erp_the_create_lands_on_the_list(): void
    {
        $this->fakeUpstream(CoreSimpleManufacturing::write(result: ['simpleManufacturingNum' => '']));

        $this->store($this->input('standard', 1))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('simple-manufacturing.index'));

        $this->assertArrayNotHasKey('number', AuditLog::query()->sole()->metadata);
    }

    // ------------------------------------------------------------ validation

    #[Test]
    public function the_vendor_schema_is_checked_before_anything_is_sent(): void
    {
        Http::fake();

        $cases = [
            'costing' => $this->input('standard', 1, ['costing' => 'fifo']),
            'type' => $this->input('standard', 1, ['type' => 3]),
            'branchId' => $this->input('standard', 1, ['branchId' => null]),
            'originLocationId' => $this->input('standard', 1, ['originLocationId' => 0]),
            'destinationLocationId' => $this->input('standard', 1, ['destinationLocationId' => 'x']),
            'date' => $this->input('standard', 1, ['date' => '01/11/2026']),
            'bomId' => $this->input('standard', 1, ['bomId' => null]),
            'qty' => $this->input('standard', 1, ['qty' => 0]),
            'notes' => $this->input('standard', 1, ['notes' => str_repeat('x', 1001)]),
            'outputs' => $this->input('standard', 2, ['outputs' => []]),
            // An assembly makes one product.
            'outputs ' => $this->input('standard', 1, ['outputs' => [
                ['productDetailId' => 2001], ['productDetailId' => 2002],
            ]]),
            'outputs.1.productDetailId' => $this->input('standard', 2, ['outputs' => [
                ['productDetailId' => 2001], ['productDetailId' => 2001],
            ]]),
            'outputs.0.expiredDate' => $this->input('standard', 1, ['outputs' => [['productDetailId' => 2001, 'expiredDate' => 'soon']]]),
            // The actual variants need the result qty / weight factor.
            'outputs.0.qty' => $this->input('actual', 1, ['outputs' => [['productDetailId' => 2001, 'qty' => null]]]),
            'outputs.0.weightFactor' => $this->input('actual', 2, ['outputs' => [['productDetailId' => 2001, 'weightFactor' => 0]]]),
            'materials' => $this->input('actual', 1, ['materials' => []]),
            'materials.1.productDetailId' => $this->input('actual', 1, ['materials' => [
                ['productDetailId' => 1051], ['productDetailId' => 1051],
            ]]),
            'materials.0.qty' => $this->input('actual', 1, ['materials' => [['productDetailId' => 1051, 'qty' => -1]]]),
        ];

        foreach ($cases as $field => $input) {
            $this->store($input)->assertSessionHasErrors(trim($field));
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function materials_are_not_sent_where_the_variant_takes_none(): void
    {
        $this->fakeUpstream($this->created());

        $this->store($this->input('standard', 1, ['materials' => [['productDetailId' => 1051, 'qty' => 3]]]))->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request): bool => ! array_key_exists('simpleManufacturingMaterials', $request->data()['simpleManufacturingDetails'][0]));
    }

    #[Test]
    public function the_erps_field_errors_land_on_the_form(): void
    {
        $this->fakeUpstream(CoreSimpleManufacturing::validationFailure([
            ['field' => 'bomID', 'message' => 'BOM not found'],
            ['field' => 'originLocationID', 'message' => 'Location is not in the branch'],
            ['field' => 'somethingElse', 'message' => 'Period is closed'],
        ]), 400);

        $this->store($this->input('standard', 1))->assertSessionHasErrors([
            'bomId' => 'BOM not found',
            'originLocationId' => 'Location is not in the branch',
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

        $this->store($this->input('standard', 1))
            ->assertRedirect(route('simple-manufacturing.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(1, $attempts);

        $audit = AuditLog::query()->sole();
        $this->assertSame('simple-manufacturing.write-unconfirmed', $audit->action);
        $this->assertSame('create', $audit->metadata['operation']);
        $this->assertNotEmpty($audit->metadata['correlation_id']);
    }

    // ---------------------------------------------------------------- update

    #[Test]
    public function a_standard_assembly_is_replaced_with_its_result_row_id(): void
    {
        $this->fakeUpstream();

        $input = $this->input('standard', 1);
        $input['outputs'][0]['id'] = 601;

        $this->update($input)
            ->assertSessionHasNoErrors()
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::UPSTREAM.'/assembly/'.CoreSimpleManufacturing::NUMBER
            && $request->data() === [
                ...self::erpHead(),
                'simpleManufacturingNum' => CoreSimpleManufacturing::NUMBER,
                'bomID' => 2429,
                'manufacturingQty' => 2,
                'additionalInfo' => 'Produksi pagi',
                'simpleManufacturingResults' => [
                    ['ID' => 601, 'productDetailID' => 2001, 'expiredDate' => '2026-12-01'],
                ],
            ]);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET');

        $audit = AuditLog::query()->sole();
        $this->assertSame('simple-manufacturing.updated', $audit->action);
        $this->assertSame(CoreSimpleManufacturing::NUMBER, $audit->metadata['number']);
    }

    #[Test]
    public function an_actual_assembly_is_replaced_with_materials_and_result_qty(): void
    {
        $this->fakeUpstream();

        $input = $this->input('actual', 1, ['notes' => null]);
        $input['materials'][0]['id'] = 501;

        $this->update($input)->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::UPSTREAM.'/assembly-actual/'.CoreSimpleManufacturing::NUMBER
            && $request->data() === [
                ...self::erpHead(),
                'simpleManufacturingNum' => CoreSimpleManufacturing::NUMBER,
                'bomID' => 2429,
                'manufacturingQty' => 2,
                // "" clears the notes on an edit.
                'additionalInfo' => '',
                'simpleManufacturingMaterials' => [
                    ['ID' => 501, 'productDetailID' => 1051, 'totalQty' => 3],
                    ['productDetailID' => 1052],
                ],
                'simpleManufacturingResults' => [
                    ['productDetailID' => 2001, 'resultQty' => 2.5, 'expiredDate' => '2026-12-01'],
                ],
            ]);
    }

    #[Test]
    public function a_standard_disassembly_is_replaced_without_row_ids(): void
    {
        $this->fakeUpstream(detail: ['bomTypeID' => 2, 'bomTypeName' => 'Disassembly']);

        $input = $this->input('standard', 2);
        $input['outputs'][0]['id'] = 601;

        $this->update($input)->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::UPSTREAM.'/disassembly/'.CoreSimpleManufacturing::NUMBER
            && $request->data()['simpleManufacturingResults'] === [
                ['productDetailID' => 2001],
                ['productDetailID' => 2002, 'expiredDate' => '2026-12-01'],
            ]);
    }

    #[Test]
    public function an_actual_disassembly_is_replaced_with_weight_factors(): void
    {
        $this->fakeUpstream(detail: ['bomTypeID' => 2, 'bomTypeName' => 'Disassembly']);

        $input = $this->input('actual', 2);
        $input['outputs'][0]['id'] = 601;

        $this->update($input)->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::UPSTREAM.'/disassembly-actual/'.CoreSimpleManufacturing::NUMBER
            && $request->data()['simpleManufacturingResults'] === [
                ['ID' => 601, 'productDetailID' => 2001, 'totalQty' => 1.5, 'weightFactor' => 60],
                ['productDetailID' => 2002, 'expiredDate' => '2026-12-01', 'weightFactor' => 40],
            ]);
    }

    #[Test]
    public function an_edit_cannot_change_the_entrys_type(): void
    {
        $this->fakeUpstream();

        $this->update($this->input('standard', 2))->assertSessionHasErrors('type');

        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    }

    #[Test]
    public function editing_an_unknown_entry_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreSimpleManufacturing::notFoundResponse(CoreSimpleManufacturing::PATH.'/'.CoreSimpleManufacturing::NUMBER), 400)]);

        $this->actingAs($this->manager())->get(route('simple-manufacturing.edit', CoreSimpleManufacturing::NUMBER))->assertNotFound();
        $this->update($this->input('standard', 1))->assertNotFound();

        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    }

    #[Test]
    public function an_unconfirmed_update_is_audited_and_lands_on_the_entry(): void
    {
        $attempts = 0;
        Http::fake(function (Request $request) use (&$attempts) {
            if ($request->method() === 'GET') {
                return Http::response(CoreSimpleManufacturing::detail());
            }

            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->update($this->input('standard', 1))
            ->assertRedirect($this->showRoute())
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(1, $attempts);
        $audit = AuditLog::query()->sole();
        $this->assertSame('simple-manufacturing.write-unconfirmed', $audit->action);
        $this->assertSame('update', $audit->metadata['operation']);
        $this->assertSame(CoreSimpleManufacturing::NUMBER, $audit->metadata['number']);
    }
}
