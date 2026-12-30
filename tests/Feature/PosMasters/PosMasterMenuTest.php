<?php

namespace Tests\Feature\PosMasters;

use App\Authorization\Role;
use App\Models\AuditLog;
use App\Models\ClosingItemMapping;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\ClosingRecaps\HoldsClosingRecaps;
use Tests\Fixtures\ClosingTotals;
use Tests\Fixtures\OmsGetMenu;
use Tests\Fixtures\OmsMenuCategory;
use Tests\TestCase;

/**
 * Menus the POS sent in closing recaps, added to the ESB (ADR-045,
 * [ESB-077]). The recap held here carries the closing menu SU-001 and the
 * POS product DRK-OCHA-01.
 */
class PosMasterMenuTest extends TestCase
{
    use HoldsClosingRecaps;
    use RefreshDatabase;

    private const CREATE_URL = 'https://stg7.esb.co.id/api-fnb-backend-int/web/corev1/master/create-menu';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->seed(RolePermissionSeeder::class);
        $this->holdRecap(ClosingTotals::revision3());

        config()->set('esb.environment', 'staging_int');
        config()->set('esb.auth.mechanism', 'static_token');
        config()->set('esb.auth.static_token', 'a-static-api-key');
        config()->set('esb.retry.base_delay_ms', 0);
    }

    private function manager(): User
    {
        $user = $this->userWithRole(Role::IntegrationOperator);
        $user->givePermissionTo(['menus.manage', 'closing-mappings.manage', 'closing-recaps.view']);

        return $user;
    }

    /**
     * @param  list<array<string, mixed>>  $menus
     */
    private function fakeUpstream(array $menus = [], mixed $create = null): void
    {
        Http::fake(fn (Request $request) => match (true) {
            str_contains($request->url(), 'create-menu') => is_callable($create)
                ? $create()
                : Http::response($create ?? OmsMenuCategory::saved([['menuID' => 179, 'menuCode' => 'SU-001', 'menuName' => 'Sushi Roll Salmon']])),
            str_contains($request->url(), 'get-menu-category') => Http::response(OmsMenuCategory::list([OmsMenuCategory::row()], count: 1)),
            default => Http::response(OmsGetMenu::response($menus, count: count($menus))),
        });
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return [
            'code' => 'SU-001',
            'name' => 'Sushi Roll Salmon',
            'shortName' => 'Sushi Roll Salmon',
            'categoryDetailId' => 34,
            'salesAccount' => 'Sales - Food',
            'cogsAccount' => 'COGS - Food',
            'discountAccount' => 'Food Discount',
            'tax' => 2,
            'otherTax' => true,
            'bomId' => 77,
            'bomName' => 'BOM Sushi Salmon',
            'templates' => [['id' => 18, 'price' => 15000]],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function store(array $overrides = [], ?User $user = null, string $source = 'closing', string $key = ClosingTotals::MENU_ID): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())
            ->post(route('pos-masters.store', ['source' => $source, 'key' => $key]), $this->input($overrides));
    }

    private function assertNothingCreated(): void
    {
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    #[Test]
    public function the_pages_need_their_permissions(): void
    {
        Http::fake();
        $viewer = $this->userWithRole(Role::Viewer);
        $noManage = $this->userWithRole(Role::IntegrationOperator);

        $this->actingAs($viewer)->get(route('pos-masters.index'))->assertForbidden();
        $this->actingAs($noManage)
            ->get(route('pos-masters.create', ['source' => 'closing', 'key' => ClosingTotals::MENU_ID]))
            ->assertForbidden();
        $this->store(user: $noManage)->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function the_list_says_which_pos_items_the_esb_lacks(): void
    {
        $this->fakeUpstream([OmsGetMenu::row(['menuID' => 190, 'menuCode' => 'drk-ocha-01', 'menuName' => 'Ocha'])]);

        $this->actingAs($this->manager())->get(route('pos-masters.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('pos-masters/index')
                ->where('canAdd', true)
                ->where('counts', ['new' => 1, 'in-esb' => 1, 'ambiguous' => 0, 'mapped' => 0])
                ->has('items.data', 2)
                ->where('items.data.0.code', 'SU-001')
                ->where('items.data.0.state', 'new')
                ->where('items.data.1.code', 'DRK-OCHA-01')
                ->where('items.data.1.state', 'in-esb')
                ->where('items.data.1.menus.0.id', 190));
    }

    #[Test]
    public function mapped_and_ambiguous_items_are_told_apart_and_filtered(): void
    {
        ClosingItemMapping::query()->create([
            'source' => 'closing', 'item_key' => ClosingTotals::MENU_ID,
            'esb_menu_id' => 1, 'esb_menu_code' => 'OLD', 'esb_menu_name' => 'Old',
        ]);
        $this->fakeUpstream([
            OmsGetMenu::row(['menuID' => 190, 'menuCode' => 'DRK-OCHA-01']),
            OmsGetMenu::row(['menuID' => 191, 'menuCode' => 'DRK-OCHA-01']),
        ]);

        $this->actingAs($this->manager())->get(route('pos-masters.index', ['state' => 'ambiguous', 'search' => 'ocha']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('counts', ['new' => 0, 'in-esb' => 0, 'ambiguous' => 1, 'mapped' => 1])
                ->has('items.data', 1)
                ->has('items.data.0.menus', 2));
    }

    #[Test]
    public function the_form_offers_the_pos_data_and_the_esbs_categories_and_templates(): void
    {
        $this->fakeUpstream([OmsGetMenu::row()]);

        $this->actingAs($this->manager())
            ->get(route('pos-masters.create', ['source' => 'closing', 'key' => ClosingTotals::MENU_ID]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('pos-masters/form')
                ->where('item.code', 'SU-001')
                ->where('item.name', 'Sushi Roll Salmon')
                ->where('item.prices', [15000])
                ->where('categories.0.detailId', 34)
                ->where('categories.0.label', 'Food-Int › Main Course-Int')
                ->where('categories.0.salesAccount', 'Sales - Food')
                // Template 307 is inactive in the ESB.
                ->where('templates', [['id' => 18, 'name' => 'RX Rest']]));
    }

    #[Test]
    public function an_item_the_pos_never_sent_is_not_found(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->manager())
            ->get(route('pos-masters.create', ['source' => 'pos_only', 'key' => 'NOPE']))->assertNotFound();
        $this->store(source: 'pos_only', key: 'NOPE')->assertNotFound();
        $this->assertNothingCreated();
    }

    #[Test]
    public function adding_a_menu_sends_it_once_maps_it_and_is_audited(): void
    {
        $this->fakeUpstream();
        $manager = $this->manager();

        $this->store(user: $manager)->assertSessionHasNoErrors()
            ->assertRedirect(route('pos-masters.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $sent = Http::recorded(fn (Request $request): bool => $request->method() === 'POST')->values();
        $this->assertCount(1, $sent);
        $this->assertSame(self::CREATE_URL, $sent[0][0]->url());
        $this->assertSame([[
            'menuCategoryDetailID' => 34,
            'bomID' => 77,
            'menuName' => 'Sushi Roll Salmon',
            'menuCode' => 'SU-001',
            'menuShortName' => 'Sushi Roll Salmon',
            'flagTax' => 2,
            'flagOtherTax' => true,
            'zeroValueText' => '',
            'salesAccount' => 'Sales - Food',
            'cogsAccount' => 'COGS - Food',
            'discountAccount' => 'Food Discount',
            'flagOpenPrice' => false,
            'printZeroValue' => false,
            'flagSeparatePrintPackage' => false,
            'flagSeparateTaxCalculation' => false,
            'menuTemplates' => [['menuTemplateID' => 18, 'price' => 15000]],
            'updateCheckerAndStation' => false,
            'menuPackages' => [],
            'menuExtras' => [],
        ]], $sent[0][0]->data());

        $mapping = ClosingItemMapping::query()->sole();
        $this->assertSame(ClosingTotals::MENU_ID, $mapping->item_key);
        $this->assertSame(179, $mapping->esb_menu_id);
        $this->assertSame('SU-001', $mapping->esb_menu_code);
        $this->assertSame(77, $mapping->bom_id);

        $audit = AuditLog::query()->where('action', 'menu.created')->sole();
        $this->assertSame($manager->id, $audit->actor_id);
        $this->assertSame(179, $audit->metadata['id']);
        $this->assertSame('SU-001', $audit->metadata['code']);
    }

    #[Test]
    public function a_pos_products_bom_goes_to_the_esb_menu_but_not_to_its_mapping(): void
    {
        $this->fakeUpstream(create: OmsMenuCategory::saved([['menuID' => 180]]));

        $this->store(['code' => 'DRK-OCHA-01', 'name' => 'Ocha Dingin'], source: 'pos_only', key: 'DRK-OCHA-01')
            ->assertSessionHasNoErrors();

        $mapping = ClosingItemMapping::query()->sole();
        $this->assertSame(180, $mapping->esb_menu_id);
        $this->assertNull($mapping->bom_id);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->data()[0]['bomID'] === 77);
    }

    #[Test]
    public function a_bom_already_mapped_is_kept_when_none_is_chosen(): void
    {
        ClosingItemMapping::query()->create([
            'source' => 'closing', 'item_key' => ClosingTotals::MENU_ID, 'bom_id' => 5, 'bom_name' => 'BOM 5',
        ]);
        $this->fakeUpstream();

        $this->store(['bomId' => null, 'bomName' => null])->assertSessionHasNoErrors();

        $mapping = ClosingItemMapping::query()->sole();
        $this->assertSame(179, $mapping->esb_menu_id);
        $this->assertSame(5, $mapping->bom_id);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && array_key_exists('bomID', $request->data()[0]));
    }

    #[Test]
    public function a_code_the_esb_has_or_an_item_already_mapped_is_not_created_again(): void
    {
        $this->fakeUpstream([OmsGetMenu::row(['menuCode' => 'su-001'])]);
        $this->store()->assertSessionHasErrors('code');

        ClosingItemMapping::query()->create([
            'source' => 'closing', 'item_key' => ClosingTotals::MENU_ID,
            'esb_menu_id' => 1, 'esb_menu_code' => 'OLD', 'esb_menu_name' => 'Old',
        ]);
        $this->store(['code' => 'OTHER'])->assertSessionHasErrors('form');

        $this->assertNothingCreated();
    }

    #[Test]
    public function the_input_is_checked_before_the_esb_is_called(): void
    {
        Http::fake();

        $this->store(['code' => ''])->assertSessionHasErrors('code');
        $this->store(['code' => str_repeat('x', 51)])->assertSessionHasErrors('code');
        $this->store(['name' => str_repeat('x', 101)])->assertSessionHasErrors('name');
        $this->store(['shortName' => str_repeat('x', 51)])->assertSessionHasErrors('shortName');
        $this->store(['categoryDetailId' => null])->assertSessionHasErrors('categoryDetailId');
        $this->store(['salesAccount' => str_repeat('x', 21)])->assertSessionHasErrors('salesAccount');
        $this->store(['tax' => null])->assertSessionHasErrors('tax');
        $this->store(['tax' => 3])->assertSessionHasErrors('tax');
        $this->store(['otherTax' => null])->assertSessionHasErrors('otherTax');
        $this->store(['templates' => [['id' => 18, 'price' => -1]]])->assertSessionHasErrors('templates.0.price');
        $this->store(['templates' => [['id' => 18, 'price' => 1], ['id' => 18, 'price' => 2]]])->assertSessionHasErrors('templates.0.id');

        Http::assertNothingSent();
    }

    #[Test]
    public function the_erps_refusal_lands_on_the_form_and_maps_nothing(): void
    {
        $this->fakeUpstream(create: OmsMenuCategory::refused('{"menuCode":["Menu Code \"SU-001\" has already been taken."]}'));

        $this->store()->assertSessionHasErrors(['code' => 'Menu Code "SU-001" has already been taken.']);

        $this->assertSame(0, ClosingItemMapping::query()->count());
    }

    #[Test]
    public function an_unconfirmed_create_is_not_repeated_or_mapped(): void
    {
        $attempts = 0;
        $this->fakeUpstream(create: function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('timed out');
        });

        $this->store()->assertRedirect(route('pos-masters.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(1, $attempts);
        $this->assertSame(0, ClosingItemMapping::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'menu.write-unconfirmed')->count());
    }

    #[Test]
    public function a_create_answered_without_an_id_warns_that_it_is_not_mapped(): void
    {
        $this->fakeUpstream(create: OmsMenuCategory::saved([]));

        $this->store()->assertRedirect(route('pos-masters.index'))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertSame(0, ClosingItemMapping::query()->count());
    }

    #[Test]
    public function the_list_shows_the_new_menu_without_waiting_for_the_kept_copy_to_expire(): void
    {
        $menus = [];
        Http::fake(function (Request $request) use (&$menus) {
            if ($request->method() === 'POST') {
                $menus[] = OmsGetMenu::row(['menuID' => 180, 'menuCode' => 'SU-001']);

                // No id: only the list can say the menu is there now.
                return Http::response(OmsMenuCategory::saved([]));
            }

            return Http::response(OmsGetMenu::response($menus, count: count($menus)));
        });
        $manager = $this->manager();

        $this->actingAs($manager)->get(route('pos-masters.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('counts.new', 2));
        $this->store(user: $manager);
        $this->actingAs($manager)->get(route('pos-masters.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('counts.new', 1)->where('counts.in-esb', 1));
    }
}
