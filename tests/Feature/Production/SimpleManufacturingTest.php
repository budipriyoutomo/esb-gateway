<?php

namespace Tests\Feature\Production;

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreSimpleManufacturing;

/**
 * Simple manufacturing ([ESB-054], S1): esb.invoke, filters under the
 * vendor's names with empty ones dropped, paging without the ESB's own URLs,
 * the stock check read with the detail, 404 for EC03100004 and for numbers
 * that would reach literal vendor paths.
 */
class SimpleManufacturingTest extends ProductionTestCase
{
    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/production/simple-manufacturing';

    private function fakeUpstream(bool $stockUsed = false, bool $stockCheckFails = false): void
    {
        Http::fake(function (Request $request) use ($stockUsed, $stockCheckFails) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_contains($path, '/stock-check/')) {
                return $stockCheckFails
                    ? Http::response(CoreSimpleManufacturing::write('EC03100032', 'Unknown Error', 'fail'), 500)
                    : Http::response(CoreSimpleManufacturing::stockCheck($stockUsed));
            }

            return str_ends_with($path, '/'.CoreSimpleManufacturing::NUMBER)
                ? Http::response(CoreSimpleManufacturing::detail())
                : Http::response(CoreSimpleManufacturing::list([CoreSimpleManufacturing::row()], count: 45, page: 2));
        });
    }

    #[Test]
    public function reading_needs_esb_invoke(): void
    {
        Http::fake();

        $this->get(route('simple-manufacturing.index'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('simple-manufacturing.index'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('simple-manufacturing.show', CoreSimpleManufacturing::NUMBER))->assertForbidden();

        $this->assertNothingReachedTheEsb();
    }

    #[Test]
    public function the_list_shows_the_rows_and_sends_the_filters_under_the_vendors_names(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('simple-manufacturing.index', [
                'number' => 'SM2026',
                'dateFrom' => '2026-11-01',
                'dateTo' => '2026-11-30',
                'branchId' => 3,
                'typeId' => 2,
                'bomName' => 'TEPUNG',
                'statusId' => 3,
                'page' => 2,
            ]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('simple-manufacturing/index')
                ->where('entries.0.number', CoreSimpleManufacturing::NUMBER)
                ->where('entries.0.bomName', 'TEPUNG SWEET MIX')
                ->where('statuses.0', ['id' => 1, 'name' => 'New'])
                ->where('types', [['id' => 1, 'name' => 'Assembly'], ['id' => 2, 'name' => 'Disassembly']])
                ->where('filters.typeId', 2)
                ->where('pagination.count', 45)
                ->missing('pagination.prev')
                ->missing('pagination.next'));

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::UPSTREAM.'?')
            && self::sentQuery($request) === [
                'bomName' => 'TEPUNG',
                'bomTypeID' => '2',
                'branchID' => '3',
                'dateFrom' => '2026-11-01',
                'dateTo' => '2026-11-30',
                'limit' => '20',
                'page' => '2',
                'simpleManufacturingNum' => 'SM2026',
                'statusID' => '3',
            ]);
    }

    #[Test]
    public function empty_filters_are_not_sent(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('simple-manufacturing.index', ['number' => '', 'bomName' => '  ', 'typeId' => '']))
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => self::sentQuery($request) === ['limit' => '20', 'page' => '1']);
    }

    #[Test]
    public function the_export_sends_the_lists_filters_and_returns_csv(): void
    {
        $this->fakeUpstream();

        $response = $this->actingAs($this->operator())
            ->get(route('simple-manufacturing.export', ['branchId' => 3, 'typeId' => 1, 'statusId' => 1]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $this->assertStringContainsString(CoreSimpleManufacturing::NUMBER.',2026-11-01,Assembly,WIP001,TEPUNG SWEET MIX,Outlet Kemang', (string) $response->getContent());

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::UPSTREAM.'?')
            && self::sentQuery($request)['branchID'] === '3'
            && self::sentQuery($request)['bomTypeID'] === '1'
            && self::sentQuery($request)['statusID'] === '1');
    }

    #[Test]
    public function exporting_needs_esb_invoke(): void
    {
        Http::fake();

        $this->actingAs(User::factory()->create())->get(route('simple-manufacturing.export'))->assertForbidden();

        $this->assertNothingReachedTheEsb();
    }

    #[Test]
    public function bad_filters_never_reach_the_esb(): void
    {
        Http::fake();

        foreach ([['limit' => 101], ['dateFrom' => 'yesterday'], ['statusId' => 'new'], ['typeId' => 3], ['dateFrom' => '2026-11-30', 'dateTo' => '2026-11-01']] as $query) {
            $this->actingAs($this->operator())->get(route('simple-manufacturing.index', $query))->assertSessionHasErrors();
        }

        $this->assertNothingReachedTheEsb();
    }

    #[Test]
    public function the_detail_shows_the_entry_its_materials_results_and_stock_check(): void
    {
        $this->fakeUpstream(stockUsed: true);

        $this->actingAs($this->operator())
            ->get(route('simple-manufacturing.show', CoreSimpleManufacturing::NUMBER))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('simple-manufacturing/show')
                ->where('entry.number', CoreSimpleManufacturing::NUMBER)
                ->where('entry.typeId', 1)
                ->has('entry.materials', 2)
                ->has('entry.results', 1)
                ->where('entry.stockUsed', true));

        Http::assertSent(fn (Request $request): bool => $request->url() === self::UPSTREAM.'/stock-check/'.CoreSimpleManufacturing::NUMBER);
    }

    #[Test]
    public function a_failed_stock_check_still_shows_the_entry(): void
    {
        $this->fakeUpstream(stockCheckFails: true);

        $this->actingAs($this->operator())
            ->get(route('simple-manufacturing.show', CoreSimpleManufacturing::NUMBER))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('entry.number', CoreSimpleManufacturing::NUMBER)
                ->where('entry.stockUsed', null));
    }

    #[Test]
    public function an_unknown_entry_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreSimpleManufacturing::notFoundResponse(CoreSimpleManufacturing::PATH.'/'.CoreSimpleManufacturing::NUMBER), 400)]);

        $this->actingAs($this->operator())->get(route('simple-manufacturing.show', CoreSimpleManufacturing::NUMBER))->assertNotFound();
    }

    #[Test]
    public function a_number_that_would_reach_a_literal_vendor_path_never_reaches_the_esb(): void
    {
        Http::fake();

        foreach (['assembly', 'assembly-actual', 'disassembly', 'disassembly-actual', 'stock-check', 'upload', rawurlencode('1/2'), '..'] as $number) {
            $this->actingAs($this->operator())->get('/simple-manufacturing/'.$number)->assertNotFound();
        }

        $this->assertNothingReachedTheEsb();
    }
}
