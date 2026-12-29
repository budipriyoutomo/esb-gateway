<?php

namespace Tests\Feature\Menus;

use App\Authorization\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\MenuBrowse;
use Tests\Fixtures\OmsGetMenu;
use Tests\TestCase;

/**
 * The one menu list (ADR-030), with a source tab:
 * - core (default): GET {{core}}/menu/browse ([ESB-012]). The Core Menu
 *   group documents no detail operation, so there is only a list.
 * - oms: GET {{fnb_backend}}/corev1/master/get-menu ([ESB-013]); rows open
 *   the OMS detail (/master-menus/{code}).
 */
class MenuTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://stg7.esb.co.id/core-int/menu/browse';

    private const OMS_URL = 'https://stg7.esb.co.id/api-fnb-backend-int/web/corev1/master/get-menu';

    protected function setUp(): void
    {
        parent::setUp();

        // As the real stores: serialized, with no classes allowed back.
        config()->set('cache.stores.array.serialize', true);
        Cache::forgetDriver();

        Cache::flush();
        $this->seed(RolePermissionSeeder::class);

        config()->set('esb.environment', 'staging_int');
        config()->set('esb.auth.mechanism', 'static_token');
        config()->set('esb.auth.static_token', 'a-static-api-key');
        config()->set('esb.retry.base_delay_ms', 0);
    }

    private function userWithRole(Role $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    private function operator(): User
    {
        return $this->userWithRole(Role::IntegrationOperator);
    }

    #[Test]
    public function guests_are_redirected_to_login(): void
    {
        $this->get(route('menus.index'))->assertRedirect(route('login'));
    }

    #[Test]
    public function reading_erp_menus_needs_esb_invoke(): void
    {
        Http::fake();

        foreach ([Role::Viewer, Role::ItAdmin] as $role) {
            $this->actingAs($this->userWithRole($role))->get(route('menus.index'))->assertForbidden();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function an_operator_can_list_menus_from_esb_core(): void
    {
        Http::fake([self::URL.'*' => Http::response(MenuBrowse::response(count: 45))]);

        $this->actingAs($this->operator())
            ->get(route('menus.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('menus/index')
                ->where('source', 'core')
                ->has('menus', 1)
                ->where('menus.0.code', 'PS01')
                ->where('menus.0.name', 'Paket Separate')
                ->where('menus.0.shortName', 'Paket Sep')
                ->where('menus.0.categoryName', 'Food')
                ->where('menus.0.categoryDetailName', 'Snack')
                ->where('pagination.page', 1)
                ->where('pagination.count', 45)
                ->where('pagination.lastPage', 3)
                ->where('filters', ['page' => 1, 'limit' => 20]));

        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === self::URL.'?page=1&limit=20');
    }

    #[Test]
    public function the_list_can_be_filtered(): void
    {
        Http::fake([self::URL.'*' => Http::response(MenuBrowse::response(page: 2))]);

        $this->actingAs($this->operator())
            ->get(route('menus.index', [
                'page' => 2,
                'menuName' => 'Paket',
                'menuCode' => 'PS01',
                'flagActive' => 0,
            ]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters', ['page' => 2, 'limit' => 20, 'menuName' => 'Paket', 'menuCode' => 'PS01', 'flagActive' => 0]));

        Http::assertSent(fn (Request $request) => $request->url()
            === self::URL.'?page=2&limit=20&menuName=Paket&menuCode=PS01&flagActive=0');
    }

    #[Test]
    public function bad_filters_are_refused_before_reaching_the_esb(): void
    {
        Http::fake();

        $this->actingAs($this->operator())
            ->get(route('menus.index', [
                'page' => 0,
                'menuCode' => str_repeat('x', 51),
                'menuName' => str_repeat('x', 101),
                'flagActive' => 2,
            ]))
            ->assertSessionHasErrors(['page', 'menuCode', 'menuName', 'flagActive']);

        Http::assertNothingSent();
    }

    // ============================================================ OMS source

    #[Test]
    public function the_oms_tab_lists_menus_from_esb_oms(): void
    {
        Http::fake([self::OMS_URL.'*' => Http::response(OmsGetMenu::response(count: 45))]);

        $this->actingAs($this->operator())
            ->get(route('menus.index', ['source' => 'oms']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('menus/index')
                ->where('source', 'oms')
                ->has('menus', 1)
                ->where('menus.0.code', 'PS01')
                ->where('menus.0.categoryName', 'Food - RX - Snack')
                ->where('pagination.lastPage', 3)
                ->where('filters', ['source' => 'oms', 'page' => 1]));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::OMS_URL.'?page=1');
    }

    #[Test]
    public function the_oms_tab_takes_only_page_and_code(): void
    {
        Http::fake([self::OMS_URL.'*' => Http::response(OmsGetMenu::response())]);

        // Get Menu documents only page and menuCode; a code alone is still
        // paged by the ESB, and Core's flagActive means nothing here.
        $this->actingAs($this->operator())
            ->get(route('menus.index', ['source' => 'oms', 'menuCode' => 'PS01', 'page' => 2, 'flagActive' => 1]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters', ['source' => 'oms', 'page' => 2, 'menuCode' => 'PS01']));

        Http::assertSent(fn (Request $request) => $request->url() === self::OMS_URL.'?page=2&menuCode=PS01');
    }

    /**
     * Three OMS menus over two ESB pages of two.
     */
    private function fakeOmsPages(): void
    {
        $pages = [
            1 => [
                OmsGetMenu::row(['menuID' => 1, 'menuCode' => 'PS01', 'menuName' => 'Paket Separate', 'categoryDetail' => 'Food - RX - Snack', 'flagTax' => 'Yes, VAT']),
                OmsGetMenu::row(['menuID' => 2, 'menuCode' => 'NS01', 'menuName' => 'Nasi Goreng', 'categoryDetail' => 'Food - Main', 'bomID' => 0, 'bomName' => 'BOM Nasi', 'flagTax' => 'Yes, VAT']),
            ],
            2 => [
                OmsGetMenu::row(['menuID' => 3, 'menuCode' => 'ES01', 'menuName' => 'Es Teh', 'categoryDetail' => 'Drink', 'bomID' => 9, 'bomName' => 'BOM Teh', 'flagTax' => 'No']),
            ],
        ];

        Http::fake(function (Request $request) use ($pages) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $page = (int) ($query['page'] ?? 1);
            $response = OmsGetMenu::response($pages[$page] ?? [], count: 3);
            $response['result']['page'] = (string) $page;
            $response['result']['limit'] = 2;

            return Http::response($response);
        });
    }

    /**
     * @param  array<string, string>  $filters
     * @return list<string> The codes listed.
     */
    private function omsCodes(array $filters): array
    {
        $codes = [];

        $this->actingAs($this->operator())
            ->get(route('menus.index', ['source' => 'oms', ...$filters]))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$codes) {
                $codes = array_column($page->toArray()['props']['menus'], 'code');
            });

        return $codes;
    }

    /**
     * ADR-044: Get Menu filters by code only, so the other filters read the
     * whole list once, keep it five minutes, and filter and page it here.
     */
    #[Test]
    public function the_oms_tab_filters_by_name_category_bom_and_tax_in_the_gateway(): void
    {
        $this->fakeOmsPages();

        $this->actingAs($this->operator())
            ->get(route('menus.index', ['source' => 'oms', 'menuName' => 'nasi']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('menus', 1)
                ->where('menus.0.code', 'NS01')
                ->where('pagination.count', 1)
                ->where('pagination.page', 1)
                ->where('listInfo.menusRead', 3)
                ->where('filters', ['source' => 'oms', 'page' => 1, 'menuName' => 'nasi']));
        Http::assertSentCount(2);

        $this->assertSame(['ES01'], $this->omsCodes(['category' => 'drink']));
        $this->assertSame(['NS01', 'ES01'], $this->omsCodes(['bom' => 'with']));
        $this->assertSame(['PS01'], $this->omsCodes(['bom' => 'without']));
        $this->assertSame(['ES01'], $this->omsCodes(['tax' => 'No']));
        $this->assertSame(['PS01', 'NS01'], $this->omsCodes(['tax' => 'Yes, VAT', 'menuCode' => '01']));
        // Read once: every filter above came from the kept list.
        Http::assertSentCount(2);

        // Refresh reads the ESB again.
        $this->assertSame(['ES01'], $this->omsCodes(['tax' => 'No', 'refresh' => '1']));
        Http::assertSentCount(4);
    }

    #[Test]
    public function gateway_filtered_oms_menus_are_paged_by_the_gateway(): void
    {
        $rows = array_map(
            fn (int $i): array => OmsGetMenu::row(['menuID' => $i, 'menuCode' => sprintf('M%02d', $i), 'menuName' => "Menu {$i}", 'flagTax' => 'No']),
            range(1, 25),
        );
        $response = OmsGetMenu::response($rows, count: 25);
        $response['result']['limit'] = 25;
        Http::fake([self::OMS_URL.'*' => Http::response($response)]);

        $this->actingAs($this->operator())
            ->get(route('menus.index', ['source' => 'oms', 'tax' => 'No', 'page' => 2]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('menus', 5)
                ->where('menus.0.code', 'M21')
                ->where('pagination.count', 25)
                ->where('pagination.lastPage', 2));
    }

    #[Test]
    public function bad_oms_filters_are_refused_before_reaching_the_esb(): void
    {
        Http::fake();

        $this->actingAs($this->operator())
            ->get(route('menus.index', ['source' => 'oms', 'page' => 0, 'menuCode' => str_repeat('x', 51), 'bom' => 'maybe', 'tax' => 'Sometimes']))
            ->assertSessionHasErrors(['page', 'menuCode', 'bom', 'tax']);

        Http::assertNothingSent();
    }

    #[Test]
    public function an_unknown_source_is_refused(): void
    {
        Http::fake();

        $this->actingAs($this->operator())
            ->get(route('menus.index', ['source' => 'pos']))
            ->assertSessionHasErrors('source');

        Http::assertNothingSent();
    }

    #[Test]
    public function the_oms_tab_needs_esb_invoke(): void
    {
        Http::fake();

        $this->actingAs($this->userWithRole(Role::Viewer))
            ->get(route('menus.index', ['source' => 'oms']))
            ->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function there_is_no_detail_page(): void
    {
        $this->actingAs($this->operator())->get('/menus/PS01')->assertNotFound();
    }
}
