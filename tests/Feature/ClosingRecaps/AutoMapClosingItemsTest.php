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
