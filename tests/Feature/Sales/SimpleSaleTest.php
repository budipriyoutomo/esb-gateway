<?php

namespace Tests\Feature\Sales;

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreSimpleSale;

/**
 * Simple sales ([ESB-058], S1): esb.invoke, filters under the vendor's
 * names with empty ones dropped, paging without the ESB's own URLs, CSV
 * export with the list's filters, 404 for EC03100004 and for numbers that
 * would reach literal vendor paths.
 */
class SimpleSaleTest extends SalesTestCase
{
    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/sales/simple-product-sales';

    private function fakeUpstream(): void
    {
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return str_ends_with($path, '/'.CoreSimpleSale::NUMBER)
                ? Http::response(CoreSimpleSale::detail())
                : Http::response(CoreSimpleSale::list([CoreSimpleSale::row()], count: 45, page: 2));
        });
    }

    #[Test]
    public function reading_needs_esb_invoke(): void
    {
        Http::fake();

        $this->get(route('simple-sales.index'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('simple-sales.index'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('simple-sales.show', CoreSimpleSale::NUMBER))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('simple-sales.export'))->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function the_list_shows_the_rows_and_sends_the_filters_under_the_vendors_names(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('simple-sales.index', [
                'number' => 'SPS2026',
                'dateFrom' => '2026-11-01',
                'dateTo' => '2026-11-30',
                'branchId' => 3,
                'customerId' => 41,
                'paymentId' => 2,
                'vatInvoiceNumber' => '010.000',
                'statusId' => 3,
                'page' => 2,
            ]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('simple-sales/index')
                ->where('sales.0.number', CoreSimpleSale::NUMBER)
                ->where('sales.0.customerName', 'PT Sentosa Abadi')
                ->where('statuses.0', ['id' => 1, 'name' => 'New'])
                ->where('payments', [['id' => 1, 'name' => 'Cash'], ['id' => 2, 'name' => 'Credit']])
                ->where('filters.customerId', 41)
                ->where('pagination.count', 45)
                ->missing('pagination.prev')
                ->missing('pagination.next'));

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::UPSTREAM.'?')
            && self::sentQuery($request) === [
                'branchID' => '3',
                'customerID' => '41',
                'dateFrom' => '2026-11-01',
                'dateTo' => '2026-11-30',
                'limit' => '20',
                'page' => '2',
                'paymentID' => '2',
                'simpleProductSalesNum' => 'SPS2026',
                'statusID' => '3',
                'vatInvoiceNum' => '010.000',
            ]);
    }

    #[Test]
    public function empty_filters_are_not_sent(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('simple-sales.index', ['number' => '', 'vatInvoiceNumber' => '  ', 'paymentId' => '']))
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => self::sentQuery($request) === ['limit' => '20', 'page' => '1']);
    }

    #[Test]
    public function bad_filters_never_reach_the_esb(): void
    {
        Http::fake();

        foreach ([['limit' => 101], ['dateFrom' => 'yesterday'], ['statusId' => 'new'], ['paymentId' => 3], ['customerId' => 0], ['dateFrom' => '2026-11-30', 'dateTo' => '2026-11-01']] as $query) {
            $this->actingAs($this->operator())->get(route('simple-sales.index', $query))->assertSessionHasErrors();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_export_sends_the_lists_filters_and_returns_csv(): void
    {
        $this->fakeUpstream();

        $response = $this->actingAs($this->operator())
            ->get(route('simple-sales.export', ['branchId' => 3, 'customerId' => 41, 'statusId' => 1]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $this->assertStringContainsString(CoreSimpleSale::NUMBER.',2026-11-01,Outlet Kemang,PT Sentosa Abadi,Credit,010.000-26.00000001', (string) $response->getContent());

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::UPSTREAM.'?')
            && self::sentQuery($request)['branchID'] === '3'
            && self::sentQuery($request)['customerID'] === '41'
            && self::sentQuery($request)['statusID'] === '1');
    }

    #[Test]
    public function the_detail_shows_the_sale_its_lines_and_costs(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('simple-sales.show', CoreSimpleSale::NUMBER))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('simple-sales/show')
                ->where('sale.number', CoreSimpleSale::NUMBER)
                ->where('sale.customerName', 'PT Sentosa Abadi')
                ->has('sale.lines', 2)
                ->has('sale.costs', 1)
                ->where('sale.total', 1665000));

        Http::assertSentCount(1);
    }

    #[Test]
    public function an_unknown_sale_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreSimpleSale::notFoundResponse(CoreSimpleSale::PATH.'/'.CoreSimpleSale::NUMBER), 400)]);

        $this->actingAs($this->operator())->get(route('simple-sales.show', CoreSimpleSale::NUMBER))->assertNotFound();
    }

    #[Test]
    public function a_number_that_would_reach_a_literal_vendor_path_never_reaches_the_esb(): void
    {
        Http::fake();

        foreach (['upload', 'export-csv', 'export-csv-all', 'export-xlsx', 'export-xml-all', rawurlencode('1/2'), '..'] as $number) {
            $this->actingAs($this->operator())->get('/simple-sales/'.$number)->assertNotFound();
        }

        Http::assertNothingSent();
    }
}
