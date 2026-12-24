<?php

namespace Tests\Feature\ClosingRecaps;

use App\Audit\AuditAction;
use App\Authorization\Role;
use App\Models\ClosingItemMapping;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\ClosingTotals;
use Tests\Fixtures\CoreLookup;
use Tests\Fixtures\OmsGetMenu;
use Tests\TestCase;

/**
 * ADR-041: unmapped closing items are matched to the FnB master menu by code,
 * previewed, then mapped in one go. The recap held here carries the closing
 * menu SU-001 and the POS product DRK-OCHA-01.
 */
class AutoMapClosingItemsTest extends TestCase
{
    use HoldsClosingRecaps;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->holdRecap();

        config()->set('esb.environment', 'staging_int');
        config()->set('esb.auth.mechanism', 'static_token');
        config()->set('esb.auth.static_token', 'a-static-api-key');
        config()->set('esb.retry.base_delay_ms', 0);
    }

    /**
     * The FnB master menu, and the Core BOM list a BOM name is looked up in.
     *
     * @param  list<array<string, mixed>>  $menus
     * @param  list<array<string, mixed>>  $boms
     */
    private function fakeMenusAndBoms(array $menus, array $boms): void
    {
        Http::fake([
            '*get-menu*' => Http::response(OmsGetMenu::response($menus, count: count($menus))),
            '*product/bom*' => Http::response(CoreLookup::pageResponse($boms, count($boms), path: '/product/bom')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function bom(int $id, string $name): array
    {
        return ['bomID' => $id, 'bomCode' => 'BOM'.$id, 'bomName' => $name, 'flagActive' => 1];
    }

    /**
     * @param  list<array<string, mixed>>  $menus
     */
    private function fakeMenus(array $menus): void
    {
        Http::fake(['*' => Http::response(OmsGetMenu::response($menus, count: count($menus)))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function menu(int $id, string $code, string $name, int $bomId = 0, string $bomName = ''): array
    {
        return OmsGetMenu::row(['menuID' => $id, 'menuCode' => $code, 'menuName' => $name, 'bomID' => $bomId, 'bomName' => $bomName]);
    }

    #[Test]
    public function only_operators_who_manage_mappings_and_reach_the_esb_may_auto_map(): void
    {
        Http::fake();
        $itAdmin = $this->userWithRole(Role::ItAdmin);

        $this->actingAs($itAdmin)->getJson(route('closing-mappings.items.auto-map.preview'))->assertForbidden();
        $this->actingAs($itAdmin)->post(route('closing-mappings.items.auto-map.apply'), ['items' => []])->assertForbidden();
        Http::assertNothingSent();
    }

    #[Test]
    public function the_preview_matches_unmapped_items_by_code_ignoring_case(): void
    {
        $this->fakeMenus([
            $this->menu(188, 'su-001', 'Sushi Roll Salmon', 77, 'BOM Sushi Salmon'),
            $this->menu(190, 'DRK-OCHA-01', 'Ocha Dingin', 91, 'BOM Ocha'),
        ]);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->getJson(route('closing-mappings.items.auto-map.preview'))
            ->assertOk()
            ->assertJsonPath('menusRead', 2)
            ->assertJsonCount(2, 'matched')
            ->assertJsonPath('matched.0.source', 'closing')
            ->assertJsonPath('matched.0.key', ClosingTotals::MENU_ID)
            ->assertJsonPath('matched.0.code', 'SU-001')
            ->assertJsonPath('matched.0.menu', ['id' => 188, 'code' => 'su-001', 'name' => 'Sushi Roll Salmon'])
            ->assertJsonPath('matched.0.bom', ['id' => 77, 'name' => 'BOM Sushi Salmon'])
            // A POS product has no BOM, whatever the ESB menu has.
            ->assertJsonPath('matched.1.source', 'pos_only')
            ->assertJsonPath('matched.1.bom', null)
            ->assertJsonCount(0, 'ambiguous')
            ->assertJsonCount(0, 'unmatched');
    }

    #[Test]
    public function the_preview_skips_mapped_items_and_lists_codes_the_esb_lacks(): void
    {
        ClosingItemMapping::query()->create([
            'source' => 'closing', 'item_key' => ClosingTotals::MENU_ID,
            'esb_menu_id' => 1, 'esb_menu_code' => 'OLD', 'esb_menu_name' => 'Old',
        ]);
        $this->fakeMenus([
            $this->menu(188, 'SU-001', 'Sushi Roll Salmon'),
            $this->menu(300, 'XYZ', 'Something else'),
        ]);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->getJson(route('closing-mappings.items.auto-map.preview'))
            ->assertOk()
            ->assertJsonCount(0, 'matched')
            ->assertJsonCount(0, 'ambiguous')
            ->assertJsonCount(1, 'unmatched')
            ->assertJsonPath('unmatched.0.key', 'DRK-OCHA-01');
    }

    #[Test]
    public function the_preview_never_guesses_between_two_esb_menus_with_one_code(): void
    {
        $this->fakeMenus([
            $this->menu(190, 'DRK-OCHA-01', 'Ocha Dingin'),
            $this->menu(191, 'drk-ocha-01', 'Ocha Dingin Large'),
        ]);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->getJson(route('closing-mappings.items.auto-map.preview'))
            ->assertOk()
            ->assertJsonCount(0, 'matched')
            ->assertJsonCount(1, 'ambiguous')
            ->assertJsonPath('ambiguous.0.key', 'DRK-OCHA-01')
            ->assertJsonCount(2, 'ambiguous.0.menus');
    }

    #[Test]
    public function every_page_of_the_master_menu_is_read(): void
    {
        $page = function (int $number, array $row): array {
            $response = OmsGetMenu::response([$row], count: 2);
            $response['result']['page'] = (string) $number;
            $response['result']['limit'] = 1;

            return $response;
        };
        Http::fake(function (Request $request) use ($page) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response(($query['page'] ?? '1') === '2'
                ? $page(2, $this->menu(190, 'DRK-OCHA-01', 'Ocha Dingin'))
                : $page(1, $this->menu(188, 'SU-001', 'Sushi Roll Salmon')));
        });

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->getJson(route('closing-mappings.items.auto-map.preview'))
            ->assertOk()
            ->assertJsonPath('menusRead', 2)
            ->assertJsonCount(2, 'matched');
    }

    #[Test]
    public function applying_maps_the_chosen_items_with_the_esb_menus_bom(): void
    {
        $this->fakeMenus([
            $this->menu(188, 'SU-001', 'Sushi Roll Salmon', 77, 'BOM Sushi Salmon'),
            $this->menu(190, 'DRK-OCHA-01', 'Ocha Dingin', 91, 'BOM Ocha'),
        ]);
        $operator = $this->userWithRole(Role::IntegrationOperator);

        $this->actingAs($operator)
            ->post(route('closing-mappings.items.auto-map.apply'), ['items' => [
                ['source' => 'closing', 'key' => ClosingTotals::MENU_ID],
                ['source' => 'pos_only', 'key' => 'DRK-OCHA-01'],
            ]])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $menu = ClosingItemMapping::query()->where('source', 'closing')->sole();
        $this->assertSame(188, $menu->esb_menu_id);
        $this->assertSame('SU-001', $menu->esb_menu_code);
        $this->assertSame('Sushi Roll Salmon', $menu->esb_menu_name);
        $this->assertSame(77, $menu->bom_id);
        $this->assertSame('BOM Sushi Salmon', $menu->bom_name);
        $this->assertSame($operator->id, $menu->updated_by);

        $product = ClosingItemMapping::query()->where('source', 'pos_only')->sole();
        $this->assertSame(190, $product->esb_menu_id);
        $this->assertNull($product->bom_id);

        $this->assertDatabaseCount('audit_logs', 2);
        $this->assertDatabaseHas('audit_logs', ['action' => AuditAction::ClosingMappingSaved->value]);
    }

    #[Test]
    public function applying_maps_only_items_that_were_chosen_and_still_match(): void
    {
        $this->fakeMenus([
            $this->menu(188, 'SU-001', 'Sushi Roll Salmon', 77, 'BOM Sushi Salmon'),
        ]);
        ClosingItemMapping::query()->create([
            'source' => 'closing', 'item_key' => ClosingTotals::MENU_ID,
            'esb_menu_id' => 1, 'esb_menu_code' => 'OLD', 'esb_menu_name' => 'Old',
        ]);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->post(route('closing-mappings.items.auto-map.apply'), ['items' => [
                // Mapped since the preview: left alone.
                ['source' => 'closing', 'key' => ClosingTotals::MENU_ID],
                // No longer in the ESB list: skipped.
                ['source' => 'pos_only', 'key' => 'DRK-OCHA-01'],
            ]])
            ->assertRedirect();

        $this->assertSame('OLD', ClosingItemMapping::query()->where('source', 'closing')->sole()->esb_menu_code);
        $this->assertSame(0, ClosingItemMapping::query()->where('source', 'pos_only')->count());
    }

    // ------------------------------------------- BOM named but not numbered

    /**
     * ADR-043: the FnB list may carry the BOM's name with no ID. The ID is
     * then looked up in Core by that exact name, which is also the ID the
     * item journals read the recipe with.
     */
    #[Test]
    public function a_bom_the_esb_menu_names_without_an_id_is_found_in_core_by_name(): void
    {
        $this->fakeMenusAndBoms(
            [$this->menu(188, 'SU-001', 'Sushi Roll Salmon', 0, 'BOM Sushi Salmon')],
            [self::bom(413, 'BOM Sushi Salmon Large'), self::bom(412, 'bom sushi salmon ')],
        );

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->getJson(route('closing-mappings.items.auto-map.preview'))
            ->assertOk()
            ->assertJsonPath('matched.0.key', ClosingTotals::MENU_ID)
            ->assertJsonPath('matched.0.bom', ['id' => 412, 'name' => 'bom sushi salmon'])
            ->assertJsonCount(0, 'bomNotFound');

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/product/bom')
            && str_contains(urldecode($request->url()), 'bomName=BOM Sushi Salmon'));
    }

    #[Test]
    public function a_bom_name_core_does_not_know_once_is_reported_not_guessed(): void
    {
        $this->fakeMenusAndBoms(
            [$this->menu(188, 'SU-001', 'Sushi Roll Salmon', 0, 'BOM Sushi Salmon')],
            [self::bom(413, 'BOM Sushi Salmon Large')],
        );

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->getJson(route('closing-mappings.items.auto-map.preview'))
            ->assertOk()
            ->assertJsonPath('matched.0.bom', null)
            ->assertJsonPath('bomNotFound.0.key', ClosingTotals::MENU_ID)
            ->assertJsonPath('bomNotFound.0.esbBomName', 'BOM Sushi Salmon');
    }

    // --------------------------------------- mapped items missing their BOM

    #[Test]
    public function a_mapped_closing_menu_without_a_bom_takes_its_esb_menus_bom(): void
    {
        ClosingItemMapping::query()->create([
            'source' => 'closing', 'item_key' => ClosingTotals::MENU_ID,
            'esb_menu_id' => 188, 'esb_menu_code' => 'SU001', 'esb_menu_name' => 'Sushi Roll Salmon',
        ]);
        ClosingItemMapping::query()->create([
            'source' => 'pos_only', 'item_key' => 'DRK-OCHA-01',
            'esb_menu_id' => 190, 'esb_menu_code' => 'OCHA', 'esb_menu_name' => 'Ocha Dingin',
        ]);
        $this->fakeMenusAndBoms([
            // Matched by the mapped menu's ID, whatever its code.
            $this->menu(188, 'SU-001-NEW', 'Sushi Roll Salmon', 77, 'BOM Sushi Salmon'),
            $this->menu(190, 'OCHA', 'Ocha Dingin', 91, 'BOM Ocha'),
        ], []);
        $operator = $this->userWithRole(Role::IntegrationOperator);

        $this->actingAs($operator)
            ->getJson(route('closing-mappings.items.auto-map.preview'))
            ->assertOk()
            ->assertJsonCount(0, 'matched')
            // A POS product needs no BOM, so it is not offered.
            ->assertJsonCount(1, 'bomFills')
            ->assertJsonPath('bomFills.0.key', ClosingTotals::MENU_ID)
            ->assertJsonPath('bomFills.0.menu', ['id' => 188, 'code' => 'SU001', 'name' => 'Sushi Roll Salmon'])
            ->assertJsonPath('bomFills.0.bom', ['id' => 77, 'name' => 'BOM Sushi Salmon']);

        $this->actingAs($operator)
            ->post(route('closing-mappings.items.auto-map.apply'), ['items' => [
                ['source' => 'closing', 'key' => ClosingTotals::MENU_ID],
            ]])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $mapping = ClosingItemMapping::query()->where('source', 'closing')->sole();
        $this->assertSame(77, $mapping->bom_id);
        $this->assertSame('BOM Sushi Salmon', $mapping->bom_name);
        // The menu the operator chose stays.
        $this->assertSame('SU001', $mapping->esb_menu_code);
        $this->assertSame($operator->id, $mapping->updated_by);
    }

    #[Test]
    public function a_mapped_closing_menu_that_has_a_bom_is_left_alone(): void
    {
        ClosingItemMapping::query()->create([
            'source' => 'closing', 'item_key' => ClosingTotals::MENU_ID,
            'esb_menu_id' => 188, 'esb_menu_code' => 'SU001', 'esb_menu_name' => 'Sushi Roll Salmon',
            'bom_id' => 5, 'bom_name' => 'Chosen by hand',
        ]);
        $this->fakeMenusAndBoms([$this->menu(188, 'SU-001', 'Sushi Roll Salmon', 77, 'BOM Sushi Salmon')], []);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->getJson(route('closing-mappings.items.auto-map.preview'))
            ->assertOk()
            ->assertJsonCount(0, 'bomFills');
    }

    #[Test]
    public function applying_validates_the_chosen_items(): void
    {
        Http::fake();

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->post(route('closing-mappings.items.auto-map.apply'), ['items' => [['source' => 'nope', 'key' => '']]])
            ->assertSessionHasErrors(['items.0.source', 'items.0.key']);

        Http::assertNothingSent();
    }
}
