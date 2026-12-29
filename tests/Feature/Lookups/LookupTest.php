<?php

namespace Tests\Feature\Lookups;

use App\Authorization\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreBom;
use Tests\Fixtures\CoreLookup;
use Tests\Fixtures\MenuBrowse;
use Tests\Fixtures\OmsGetMenu;
use Tests\Fixtures\OmsMenuCategory;
use Tests\TestCase;

/**
 * GET /lookups/{kind} — JSON for searchable pickers ([ESB-019]).
 */
class LookupTest extends TestCase
{
    use RefreshDatabase;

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

    /**
     * The query string the gateway sent upstream.
     *
     * @return array<string, mixed>
     */
    private static function sentQuery(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }

    private function operator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::IntegrationOperator->value);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function lookup(string $kind, array $query = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->operator())
            ->getJson(route('lookups.show', ['kind' => $kind, ...$query]));
    }

    // ---------------------------------------------------------------- access

    #[Test]
    public function guests_are_refused(): void
    {
        $this->getJson(route('lookups.show', 'branches'))->assertUnauthorized();
    }

    #[Test]
    public function reading_erp_data_requires_esb_invoke(): void
    {
        Http::fake();
        $viewer = User::factory()->create();
        $viewer->assignRole(Role::Viewer->value);

        $this->lookup('branches', user: $viewer)->assertForbidden();
        Http::assertNothingSent();
    }

    #[Test]
    public function an_unknown_kind_is_a_404(): void
    {
        Http::fake();

        $this->lookup('vendors')->assertNotFound();
        Http::assertNothingSent();
    }

    // ------------------------------------------------------- whole-list kinds

    #[Test]
    public function branches_come_from_the_active_branch_list(): void
    {
        Http::fake(['*' => Http::response(CoreLookup::listResponse(CoreLookup::branches()))]);

        $this->lookup('branches')
            ->assertOk()
            ->assertExactJson([
                'options' => [
                    ['value' => '1', 'label' => 'Jakarta Pusat', 'code' => 'JKT', 'meta' => []],
                    ['value' => '2', 'label' => 'Bandung', 'code' => 'BDG', 'meta' => []],
                    ['value' => '3', 'label' => 'Surabaya', 'code' => 'SBY', 'meta' => []],
                ],
                'hasMore' => false,
            ]);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && str_contains($request->url(), '/branch?')
            && (self::sentQuery($request)['flagActive'] ?? null) === '1');
    }

    #[Test]
    public function a_whole_list_is_searched_in_the_gateway(): void
    {
        Http::fake(['*' => Http::response(CoreLookup::listResponse(CoreLookup::suppliers(), '/supplier/list'))]);

        $this->lookup('suppliers', ['search' => 'maju'])
            ->assertOk()
            ->assertJsonPath('options.0.label', 'CV Maju Jaya')
            ->assertJsonCount(1, 'options');

        // The search is not sent: /supplier/list documents no name filter.
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/supplier/list')
            && ! str_contains($request->url(), 'maju'));
    }

    #[Test]
    public function locations_are_narrowed_to_a_branch_without_sending_an_array_filter(): void
    {
        Http::fake(['*' => Http::response(CoreLookup::listResponse(CoreLookup::locations(), '/location/list'))]);

        $this->lookup('locations', ['branchId' => 1])
            ->assertOk()
            ->assertJsonCount(2, 'options')
            ->assertJsonPath('options.1.label', 'Dapur');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/location/list')
            && (self::sentQuery($request)['flagActive'] ?? null) === '1'
            && ! str_contains($request->url(), 'branchID'));
    }

    #[Test]
    public function cash_and_bank_accounts_are_narrowed_to_a_branch(): void
    {
        Http::fake(['*' => Http::response(CoreLookup::listResponse(CoreLookup::cashBankAccounts(), '/accounting/coa/cash-bank'))]);

        $this->lookup('cash-bank-accounts', ['branchId' => 2])
            ->assertOk()
            ->assertExactJson([
                'options' => [['value' => '1201', 'label' => 'Kas Bandung', 'code' => '1201', 'meta' => ['branchId' => 2]]],
                'hasMore' => false,
            ]);
    }

    #[Test]
    public function statuses_list_every_erp_status(): void
    {
        Http::fake(['*' => Http::response(CoreLookup::listResponse(CoreLookup::statuses(), '/common/status'))]);

        $this->lookup('statuses')->assertOk()->assertJsonCount(3, 'options');
    }

    #[Test]
    public function metrics_category_types_and_taxes_come_from_their_common_lists(): void
    {
        Http::fake([
            '*/common/metrics*' => Http::response(CoreLookup::listResponse(CoreLookup::metrics(), '/common/metrics')),
            '*/common/category-types/list*' => Http::response(CoreLookup::listResponse(CoreLookup::categoryTypes(), '/common/category-types/list')),
            '*/tax/list*' => Http::response(CoreLookup::listResponse(CoreLookup::taxes(), '/tax/list')),
        ]);

        $this->lookup('metrics')->assertOk()->assertJsonCount(2, 'options');
        $this->lookup('category-types')->assertOk()->assertJsonPath('options.1.label', 'Asset');
        $this->lookup('taxes', ['search' => 'pb'])->assertOk()
            ->assertJsonPath('options', [['value' => '3', 'label' => 'PB1', 'code' => null, 'meta' => ['rate' => 10]]]);
    }

    #[Test]
    public function product_reference_lists_come_from_their_whole_lists(): void
    {
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = parse_url($request->url(), PHP_URL_PATH).'?'.http_build_query(self::sentQuery($request));

            return match (true) {
                str_contains($request->url(), '/product/category/all') => Http::response(CoreLookup::listResponse(CoreLookup::productCategories(), '/product/category/all')),
                str_contains($request->url(), '/product/sub-category/all') => Http::response(CoreLookup::listResponse(CoreLookup::productSubCategories(), '/product/sub-category/all')),
                str_contains($request->url(), '/units/list') => Http::response(CoreLookup::listResponse(CoreLookup::units(), '/units/list')),
                default => Http::response(CoreLookup::listResponse(CoreLookup::currencies(), '/common/currency/active')),
            };
        });

        $this->lookup('product-categories')->assertOk()->assertJsonCount(2, 'options');
        $this->lookup('product-sub-categories')->assertOk()->assertJsonCount(1, 'options');
        $this->lookup('units', ['search' => 'sa'])->assertOk()->assertJsonPath('options.0.label', 'SAK');
        $this->lookup('currencies')->assertOk()->assertJsonPath('options.1.code', 'USD');

        $this->assertSame([
            '/core-int/product/category/all?',
            '/core-int/product/sub-category/all?flagActive=1',
            '/core-int/units/list?flagActive=1',
            '/core-int/common/currency/active?',
        ], $sent);
    }

    #[Test]
    public function product_details_are_searched_by_name_in_the_erp(): void
    {
        $sent = null;
        Http::fake(function (Request $request) use (&$sent) {
            $sent = self::sentQuery($request);

            return Http::response(CoreLookup::pageResponse(CoreLookup::productDetails(), 30, 1, 20, '/product-detail/browse'));
        });

        $this->lookup('product-details', ['search' => 'beras'])
            ->assertOk()
            ->assertJsonPath('options.0.value', '501')
            ->assertJsonPath('hasMore', true);

        $this->assertSame(['productName' => 'beras', 'page' => '1', 'limit' => '20'], $sent);
    }

    #[Test]
    public function customer_pricelist_products_come_from_their_own_browse(): void
    {
        $sent = null;
        $path = null;
        Http::fake(function (Request $request) use (&$sent, &$path) {
            $sent = self::sentQuery($request);
            $path = parse_url($request->url(), PHP_URL_PATH);

            return Http::response(CoreLookup::pageResponse([
                ['productDetailID' => 1051, 'productID' => 80, 'productCode' => 'SL00048', 'productName' => 'Nata de Coco', 'uom' => 'PCS', 'uomID' => 3, 'category' => 'Topping', 'subCategory' => 'Jelly'],
            ], 1, 1, 20, '/product/browse-customer-pricelist'));
        });

        $this->lookup('customer-pricelist-products', ['search' => 'nata'])
            ->assertOk()
            ->assertJsonPath('options.0.value', '1051')
            ->assertJsonPath('options.0.label', 'Nata de Coco')
            ->assertJsonPath('options.0.code', 'SL00048')
            ->assertJsonPath('options.0.meta.uomName', 'PCS')
            ->assertJsonPath('hasMore', false);

        $this->assertSame('/core-int/product/browse-customer-pricelist', $path);
        $this->assertSame(['productName' => 'nata', 'page' => '1', 'limit' => '20'], $sent);
    }

    #[Test]
    public function active_purposes_are_searched_by_name_in_the_erp(): void
    {
        $sent = null;
        Http::fake(function (Request $request) use (&$sent) {
            $sent = self::sentQuery($request);

            return Http::response(CoreLookup::pageResponse(CoreLookup::purposes(), 2, 1, 20, '/purpose'));
        });

        $this->lookup('purposes', ['search' => 'waste'])
            ->assertOk()
            ->assertJsonPath('options.0.value', '7')
            ->assertJsonCount(1, 'options')
            ->assertJsonPath('hasMore', false);

        $this->assertSame(['purposeName' => 'waste', 'flagActive' => '1', 'page' => '1', 'limit' => '20'], $sent);
    }

    #[Test]
    public function active_bills_of_material_are_searched_by_name_in_the_erp(): void // ADR-032
    {
        $sent = null;
        Http::fake(function (Request $request) use (&$sent) {
            $sent = self::sentQuery($request);

            return Http::response(CoreBom::listResponse([CoreBom::row()], count: 21));
        });

        $this->lookup('bills-of-material', ['search' => 'nasi'])
            ->assertOk()
            ->assertJsonPath('options.0.value', '412')
            ->assertJsonPath('options.0.label', 'Nasi Goreng Spesial')
            ->assertJsonPath('options.0.code', 'BOM-NG01')
            ->assertJsonPath('options.0.meta.productName', 'Nasi Goreng Spesial')
            ->assertJsonPath('options.0.meta.uomName', 'Porsi')
            ->assertJsonPath('hasMore', true);

        $this->assertSame(['bomName' => 'nasi', 'flagActive' => '1', 'page' => '1', 'limit' => '20'], $sent);
    }

    #[Test]
    public function active_menus_are_searched_by_name_in_the_core_menu_browse(): void // ADR-032
    {
        $sent = null;
        Http::fake(function (Request $request) use (&$sent) {
            $sent = $request->url();

            return Http::response(MenuBrowse::response([
                MenuBrowse::row(),
                MenuBrowse::row(['menuID' => 0, 'menuName' => 'Blank']),
            ], count: 21));
        });

        $this->lookup('menus', ['search' => 'paket'])
            ->assertOk()
            ->assertJsonCount(1, 'options')
            ->assertJsonPath('options.0.value', '5564')
            ->assertJsonPath('options.0.label', 'Paket Separate')
            ->assertJsonPath('options.0.code', 'PS01')
            ->assertJsonPath('hasMore', true);

        $this->assertStringStartsWith('https://stg7.esb.co.id/core-int/menu/browse?', (string) $sent);
        parse_str((string) parse_url((string) $sent, PHP_URL_QUERY), $query);
        $this->assertSame(['menuName' => 'paket', 'flagActive' => '1', 'page' => '1', 'limit' => '20'], $query);
    }

    // ------------------------------------------------------------- OMS kinds

    #[Test]
    public function menu_categories_are_read_page_by_page_from_the_oms(): void
    {
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = $request->url();

            return Http::response(OmsMenuCategory::list([
                OmsMenuCategory::row(),
                OmsMenuCategory::row(['menuCategoryID' => 17, 'menuCategoryName' => 'Drink-Int', 'menuCategoryCode' => 'DINT']),
            ], page: 1, count: 16));
        });

        // The vendor has no search: the page is searched in the gateway.
        $this->lookup('menu-categories', ['search' => 'drink'])
            ->assertOk()
            ->assertJsonCount(1, 'options')
            ->assertJsonPath('options.0.value', '17')
            ->assertJsonPath('options.0.label', 'Drink-Int')
            ->assertJsonPath('options.0.code', 'DINT')
            ->assertJsonPath('hasMore', true);

        $this->assertSame(['https://stg7.esb.co.id/api-fnb-backend-int/web/corev1/master/get-menu-category?page=1'], $sent);
    }

    #[Test]
    public function menu_category_details_are_named_with_their_category(): void
    {
        Http::fake(['*' => Http::response(OmsMenuCategory::list([OmsMenuCategory::row()], page: 1, count: 1))]);

        $this->lookup('menu-category-details')
            ->assertOk()
            ->assertJsonPath('options.0.value', '34')
            ->assertJsonPath('options.0.label', 'Food-Int › Main Course-Int')
            ->assertJsonPath('hasMore', false);
    }

    #[Test]
    public function pos_menus_are_read_from_the_oms_master_menu_list(): void
    {
        $sent = null;
        Http::fake(function (Request $request) use (&$sent) {
            $sent = $request->url();

            return Http::response(OmsGetMenu::response());
        });

        $this->lookup('pos-menus', ['page' => 2])
            ->assertOk()
            ->assertJsonPath('options.0.value', '5564')
            ->assertJsonPath('options.0.label', 'Paket Separate')
            ->assertJsonPath('options.0.code', 'PS01');

        $this->assertSame('https://stg7.esb.co.id/api-fnb-backend-int/web/corev1/master/get-menu?page=2', $sent);
    }

    /**
     * ADR-032 revised (ADR-040): a closing item takes its BOM from the ESB
     * menu's own setting, so the option carries it.
     */
    #[Test]
    public function a_pos_menu_option_carries_the_menus_bill_of_material(): void
    {
        Http::fake(['*' => Http::response(OmsGetMenu::response([
            OmsGetMenu::row(['bomID' => 77, 'bomName' => 'BOM Paket']),
            OmsGetMenu::row(['menuID' => 5565, 'menuCode' => 'PS02']),
            // The ESB names a BOM without numbering it: the name still travels.
            OmsGetMenu::row(['menuID' => 5566, 'menuCode' => 'PS03', 'bomID' => 0, 'bomName' => 'BOM Paket Besar']),
        ], count: 3))]);

        $this->lookup('pos-menus')
            ->assertOk()
            ->assertJsonPath('options.0.meta', ['bomId' => 77, 'bomName' => 'BOM Paket'])
            ->assertJsonPath('options.1.meta', ['bomId' => null, 'bomName' => null])
            ->assertJsonPath('options.2.meta', ['bomId' => null, 'bomName' => 'BOM Paket Besar']);
    }

    /**
     * ADR-044: Get Menu has no name search, so a searched menu is looked for
     * in the whole list, the same one /menus?source=oms filters.
     */
    #[Test]
    public function a_pos_menu_search_finds_menus_on_every_oms_page(): void
    {
        $pages = [];
        Http::fake(function (Request $request) use (&$pages) {
            $page = (int) self::sentQuery($request)['page'];
            $pages[] = $page;

            $response = OmsGetMenu::response([
                $page === 3
                    ? OmsGetMenu::row(['menuID' => 900, 'menuCode' => 'NG01', 'menuName' => 'Nasi Goreng', 'menuShortName' => 'Nasgor', 'bomID' => 77, 'bomName' => 'BOM Nasi'])
                    : OmsGetMenu::row(['menuID' => 100 + $page]),
            ], count: 45);
            $response['result']['page'] = (string) $page;

            return Http::response($response);
        });

        // By name, code and short name; page 1 of the answer has it already.
        foreach (['nasi goreng', 'ng01', 'nasgor'] as $search) {
            $this->lookup('pos-menus', ['search' => $search])
                ->assertOk()
                ->assertJsonCount(1, 'options')
                ->assertJsonPath('options.0.value', '900')
                ->assertJsonPath('options.0.label', 'Nasi Goreng')
                ->assertJsonPath('options.0.meta', ['bomId' => 77, 'bomName' => 'BOM Nasi'])
                ->assertJsonPath('hasMore', false);
        }

        // Read once, then searched from the kept copy.
        $this->assertSame([1, 2, 3], $pages);
    }

    #[Test]
    public function pos_menu_search_results_are_paged_by_the_gateway(): void
    {
        $rows = array_map(
            static fn (int $i): array => OmsGetMenu::row(['menuID' => $i, 'menuCode' => "M{$i}", 'menuName' => "Paket {$i}"]),
            range(1, 25),
        );
        $response = OmsGetMenu::response($rows, count: 25);
        $response['result']['limit'] = 25;
        Http::fake(['*' => Http::response($response)]);

        $this->lookup('pos-menus', ['search' => 'paket'])
            ->assertJsonCount(20, 'options')
            ->assertJsonPath('hasMore', true);
        $this->lookup('pos-menus', ['search' => 'paket', 'page' => 2])
            ->assertJsonCount(5, 'options')
            ->assertJsonPath('options.0.value', '21')
            ->assertJsonPath('hasMore', false);
    }

    // ------------------------------------------------------ ESB-paginated kinds

    #[Test]
    public function account_search_by_number_or_description_is_sent_to_the_erp(): void
    {
        Http::fake(['*' => Http::response(CoreLookup::pageResponse(CoreLookup::coaAccounts(), count: 45, page: 2))]);

        $this->lookup('coa-accounts', ['search' => '61', 'page' => 2])
            ->assertOk()
            ->assertJsonPath('options.0.value', '6101')
            ->assertJsonPath('hasMore', true);

        $this->lookup('coa-accounts', ['search' => 'listrik']);

        Http::assertSent(function (Request $request): bool {
            $query = self::sentQuery($request);

            return ($query['coaNo'] ?? null) === '61'
                && ($query['page'] ?? null) === '2'
                && ! isset($query['description']);
        });
        Http::assertSent(function (Request $request): bool {
            $query = self::sentQuery($request);

            return ($query['description'] ?? null) === 'listrik' && ! isset($query['coaNo']);
        });
    }

    #[Test]
    public function transfer_products_need_a_branch(): void
    {
        Http::fake();

        $this->lookup('transfer-products', ['search' => 'beras'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('branchId');

        Http::assertNothingSent();
    }

    #[Test]
    public function transfer_products_are_searched_by_name_for_the_branch(): void
    {
        Http::fake(['*' => Http::response(CoreLookup::pageResponse(CoreLookup::transferProducts(), count: 1, path: '/product/browse-transfer'))]);

        $this->lookup('transfer-products', ['branchId' => 1, 'search' => 'beras'])
            ->assertOk()
            ->assertJsonPath('options.0.meta.uomName', 'KG')
            ->assertJsonPath('hasMore', false);

        Http::assertSent(function (Request $request): bool {
            $query = self::sentQuery($request);

            return str_contains($request->url(), '/product/browse-transfer')
                && ($query['branchID'] ?? null) === '1'
                && ($query['productName'] ?? null) === 'beras';
        });
    }

    // ---------------------------------------------------- sales ([ESB-060])

    #[Test]
    public function active_customers_are_searched_by_name_in_the_erp(): void
    {
        Http::fake(['*' => Http::response(CoreLookup::pageResponse(CoreLookup::customers(), count: 45, path: '/customer'))]);

        $this->lookup('customers', ['search' => 'sentosa'])
            ->assertOk()
            ->assertJsonPath('options.0', [
                'value' => '41',
                'label' => 'PT Sentosa Abadi',
                'code' => 'C-041',
                'meta' => ['address' => 'Jl. Sudirman 1', 'paymentDueDays' => 30],
            ])
            ->assertJsonPath('options.1.meta', [])
            ->assertJsonPath('hasMore', true);

        Http::assertSent(function (Request $request): bool {
            $query = self::sentQuery($request);

            return str_contains($request->url(), '/customer?')
                && ($query['customerName'] ?? null) === 'sentosa'
                && ($query['flagActive'] ?? null) === '1';
        });
    }

    #[Test]
    public function customer_branches_need_a_customer(): void
    {
        Http::fake();

        $this->lookup('customer-branches')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('customerId');
        $this->lookup('branches', ['customerId' => 'abc'])->assertJsonValidationErrors('customerId');

        Http::assertNothingSent();
    }

    #[Test]
    public function customer_branches_are_the_customers_active_ones(): void
    {
        Http::fake(['*' => Http::response(CoreLookup::listResponse(CoreLookup::customerBranches(), '/customer/list/branch'))]);

        $this->lookup('customer-branches', ['customerId' => 41, 'search' => 'kemang'])
            ->assertOk()
            ->assertExactJson([
                'options' => [['value' => '7', 'label' => 'Cabang Kemang', 'code' => null, 'meta' => []]],
                'hasMore' => false,
            ]);

        Http::assertSent(function (Request $request): bool {
            $query = self::sentQuery($request);

            return str_contains($request->url(), '/customer/list/branch?')
                && ($query['customerID'] ?? null) === '41'
                && ($query['flagActive'] ?? null) === '1';
        });
    }

    #[Test]
    public function inactive_sales_representatives_are_not_offered(): void
    {
        Http::fake(['*' => Http::response(CoreLookup::listResponse(CoreLookup::salesRepresentatives(), '/sales-representative/list'))]);

        $this->lookup('sales-representatives')
            ->assertOk()
            ->assertExactJson([
                'options' => [
                    ['value' => '5', 'label' => 'Andi', 'code' => 'S-05', 'meta' => []],
                    ['value' => '9', 'label' => 'Citra', 'code' => null, 'meta' => []],
                ],
                'hasMore' => false,
            ]);
    }

    #[Test]
    public function customer_categories_are_read_whole_and_only_active_ones_offered(): void
    {
        Http::fake(['*' => Http::response(CoreLookup::listResponse([
            ['customerCategoryID' => 2, 'customerCategoryName' => 'Corporate', 'flagActive' => 1],
            ['customerCategoryID' => 3, 'customerCategoryName' => 'Retail (old)', 'flagActive' => 0],
        ], '/customer/category'))]);

        $this->lookup('customer-categories', ['search' => 'corp'])
            ->assertOk()
            ->assertExactJson([
                'options' => [['value' => '2', 'label' => 'Corporate', 'code' => null, 'meta' => []]],
                'hasMore' => false,
            ]);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/customer/category?')
            && (self::sentQuery($request)['flagActive'] ?? null) === '1');
    }

    // ------------------------------------------------------------- validation

    #[Test]
    public function the_query_is_bounded(): void
    {
        Http::fake();

        $this->lookup('branches', ['search' => str_repeat('x', 101)])->assertJsonValidationErrors('search');
        $this->lookup('branches', ['page' => 0])->assertJsonValidationErrors('page');
        $this->lookup('branches', ['branchId' => 'abc'])->assertJsonValidationErrors('branchId');

        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------- failure

    #[Test]
    public function an_erp_failure_is_a_json_error_without_the_raw_message(): void
    {
        Http::fake(['*' => Http::response([
            'status' => 'fail',
            'code' => 'EC03100032',
            'message' => 'SQLSTATE[42S22] internal detail',
            'result' => null,
        ], 500)]);

        $response = $this->lookup('branches');

        $response->assertStatus(502)->assertJsonStructure(['message', 'correlationId']);
        $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
    }
}
