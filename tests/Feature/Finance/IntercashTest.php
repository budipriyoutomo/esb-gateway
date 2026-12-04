<?php

namespace Tests\Feature\Finance;

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreIntercash;

/**
 * Intercash ([ESB-066], S1): transfers between the company's own cash /
 * bank accounts. esb.invoke, filters under the vendor's names with empty
 * ones dropped, CSV export with the list's filters, 404 for EC03100004 and
 * for unusable numbers.
 */
class IntercashTest extends FinanceTestCase
{
    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/intercash';

    private function fakeUpstream(): void
    {
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            return str_ends_with($path, '/'.CoreIntercash::NUMBER)
                ? Http::response(CoreIntercash::detail())
                : Http::response(CoreIntercash::list([CoreIntercash::row()], count: 45, page: 2));
        });
    }

    #[Test]
    public function reading_needs_esb_invoke(): void
    {
        Http::fake();

        $this->get(route('intercash.index'))->assertRedirect(route('login'));

        foreach ([route('intercash.index'), route('intercash.show', CoreIntercash::NUMBER), route('intercash.export')] as $url) {
            $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_list_shows_the_rows_and_sends_the_filters_under_the_vendors_names(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('intercash.index', [
                'number' => 'IC2026',
                'dateFrom' => '2026-11-01',
                'dateTo' => '2026-11-30',
                'sourceBranchId' => 3,
                'destinationBranchId' => 5,
                'statusId' => 3,
                'page' => 2,
            ]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('intercash/index')
                ->where('transfers.0.number', CoreIntercash::NUMBER)
                ->where('transfers.0.sourceBranchName', 'Outlet Kemang')
                ->where('transfers.0.destinationBranchName', 'Outlet Senopati')
                ->where('statuses', [['id' => 1, 'name' => 'New'], ['id' => 3, 'name' => 'Authorized']])
                ->where('filters.sourceBranchId', 3)
                ->where('filters.destinationBranchId', 5)
                ->where('pagination.count', 45)
                ->missing('pagination.prev')
                ->missing('pagination.next'));

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::UPSTREAM.'?')
            && self::sentQuery($request) === [
                'dateFrom' => '2026-11-01',
                'dateTo' => '2026-11-30',
                'destinationBranchID' => '5',
                'intercashNum' => 'IC2026',
                'limit' => '20',
                'page' => '2',
                'sourceBranchID' => '3',
                'statusID' => '3',
            ]);
    }

    #[Test]
    public function empty_filters_are_not_sent(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('intercash.index', ['number' => ' ', 'sourceBranchId' => '', 'statusId' => '']))
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => self::sentQuery($request) === ['limit' => '20', 'page' => '1']);
    }

    #[Test]
    public function bad_filters_never_reach_the_esb(): void
    {
        Http::fake();

        foreach ([['limit' => 101], ['dateTo' => '30/11/2026'], ['statusId' => 2], ['sourceBranchId' => 0], ['destinationBranchId' => 'x'], ['dateFrom' => '2026-11-30', 'dateTo' => '2026-11-01']] as $query) {
            $this->actingAs($this->operator())->get(route('intercash.index', $query))->assertSessionHasErrors();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_export_sends_the_lists_filters_and_returns_csv(): void
    {
        $this->fakeUpstream();

        $response = $this->actingAs($this->operator())
            ->get(route('intercash.export', ['sourceBranchId' => 3, 'statusId' => 1]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $this->assertStringContainsString(CoreIntercash::NUMBER.',2026-11-01,Outlet Kemang,1101,Outlet Senopati,1102', (string) $response->getContent());

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::UPSTREAM.'?')
            && self::sentQuery($request)['sourceBranchID'] === '3'
            && self::sentQuery($request)['statusID'] === '1');
    }

    #[Test]
    public function the_detail_shows_both_sides_and_the_other_expenses(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('intercash.show', CoreIntercash::NUMBER))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('intercash/show')
                ->where('transfer.number', CoreIntercash::NUMBER)
                ->where('transfer.sourceAccountName', 'Kas Kemang')
                ->where('transfer.destinationTotal', 2490000)
                ->where('transfer.otherExpensesAccountNumber', '6201'));

        Http::assertSentCount(1);
    }

    #[Test]
    public function an_unknown_intercash_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreIntercash::notFoundResponse(CoreIntercash::PATH.'/'.CoreIntercash::NUMBER), 400)]);

        $this->actingAs($this->operator())->get(route('intercash.show', CoreIntercash::NUMBER))->assertNotFound();
    }

    #[Test]
    public function an_unusable_number_never_reaches_the_esb(): void
    {
        Http::fake();

        foreach (['export-all', rawurlencode('1/2'), '..'] as $number) {
            $this->actingAs($this->operator())->get('/intercash/'.$number)->assertNotFound();
        }

        Http::assertNothingSent();
    }
}
