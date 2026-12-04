<?php

namespace Tests\Feature\Finance;

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreReceipt;

/**
 * Receipts and Cash Received ([ESB-062], S1): one /receipt module. The
 * Receipt menu lists every receipt; Cash Received is the same list locked to
 * paymentID 1 (cash), its export included. esb.invoke, filters under the
 * vendor's names with empty ones dropped, 404 for EC03100004 and for numbers
 * that would reach a literal vendor path. The detail lacks branch names: the
 * branch lookup supplies them and never fails the page.
 */
class ReceiptTest extends FinanceTestCase
{
    private const UPSTREAM = 'https://stg7.esb.co.id/core-int/receipt';

    private function fakeUpstream(bool $branchesFail = false): void
    {
        Http::fake(function (Request $request) use ($branchesFail) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_ends_with($path, '/branch')) {
                return $branchesFail
                    ? Http::response(['status' => 'fail', 'code' => 'EC03100005', 'message' => 'Server Error', 'result' => null, 'errors' => null], 500)
                    : Http::response(CoreReceipt::branches());
            }

            return str_ends_with($path, '/'.CoreReceipt::NUMBER)
                ? Http::response(CoreReceipt::detail())
                : Http::response(CoreReceipt::list([CoreReceipt::row()], count: 45, page: 2));
        });
    }

    #[Test]
    public function reading_needs_esb_invoke(): void
    {
        Http::fake();

        $this->get(route('receipts.index'))->assertRedirect(route('login'));

        foreach ([
            route('receipts.index'),
            route('cash-received.index'),
            route('receipts.show', CoreReceipt::NUMBER),
            route('receipts.export'),
            route('cash-received.export'),
        ] as $url) {
            $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_receipt_list_shows_the_rows_and_sends_the_filters_under_the_vendors_names(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('receipts.index', [
                'number' => 'RC2026',
                'dateFrom' => '2026-11-01',
                'dateTo' => '2026-11-30',
                'branchId' => 3,
                'customerId' => 41,
                'paymentId' => 2,
                'statusId' => 38,
                'page' => 2,
            ]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('receipts/index')
                ->where('cashOnly', false)
                ->where('receipts.0.number', CoreReceipt::NUMBER)
                ->where('receipts.0.customerName', 'PT Sentosa Abadi')
                ->where('statuses.0', ['id' => 1, 'name' => 'New'])
                ->where('statuses.1', ['id' => 38, 'name' => 'Waiting For Approval'])
                ->where('payments', [['id' => 1, 'name' => 'Cash'], ['id' => 2, 'name' => 'Credit']])
                ->where('filters.paymentId', 2)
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
                'receiptNum' => 'RC2026',
                'statusID' => '38',
            ]);
    }

    #[Test]
    public function cash_received_is_the_receipt_list_locked_to_cash(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('cash-received.index', ['paymentId' => 2, 'branchId' => 3]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('receipts/index')
                ->where('cashOnly', true)
                ->where('filters.branchId', 3)
                ->missing('filters.paymentId'));

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::UPSTREAM.'?')
            && self::sentQuery($request) === ['branchID' => '3', 'limit' => '20', 'page' => '1', 'paymentID' => '1']);
    }

    #[Test]
    public function empty_filters_are_not_sent(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('receipts.index', ['number' => '', 'paymentId' => '', 'customerId' => '']))
            ->assertOk();

        Http::assertSent(fn (Request $request): bool => self::sentQuery($request) === ['limit' => '20', 'page' => '1']);
    }

    #[Test]
    public function bad_filters_never_reach_the_esb(): void
    {
        Http::fake();

        foreach ([['limit' => 101], ['dateFrom' => 'yesterday'], ['statusId' => 'new'], ['statusId' => 4], ['paymentId' => 3], ['customerId' => 0], ['dateFrom' => '2026-11-30', 'dateTo' => '2026-11-01']] as $query) {
            $this->actingAs($this->operator())->get(route('receipts.index', $query))->assertSessionHasErrors();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_export_sends_the_lists_filters_and_returns_csv(): void
    {
        $this->fakeUpstream();

        $response = $this->actingAs($this->operator())
            ->get(route('receipts.export', ['branchId' => 3, 'customerId' => 41, 'statusId' => 1]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $this->assertStringContainsString('attachment; filename="receipts-', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString(CoreReceipt::NUMBER.',2026-11-01,Outlet Kemang,PT Sentosa Abadi,Credit', (string) $response->getContent());

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::UPSTREAM.'?')
            && self::sentQuery($request)['branchID'] === '3'
            && self::sentQuery($request)['customerID'] === '41'
            && self::sentQuery($request)['statusID'] === '1');
    }

    #[Test]
    public function the_cash_received_export_is_locked_to_cash(): void
    {
        $this->fakeUpstream();

        $response = $this->actingAs($this->operator())
            ->get(route('cash-received.export', ['paymentId' => 2]))
            ->assertOk();

        $this->assertStringContainsString('attachment; filename="cash-received-', (string) $response->headers->get('Content-Disposition'));

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::UPSTREAM.'?')
            && self::sentQuery($request)['paymentID'] === '1');
        Http::assertNotSent(fn (Request $request): bool => (self::sentQuery($request)['paymentID'] ?? null) === '2');
    }

    #[Test]
    public function the_detail_shows_the_receipt_its_lines_and_the_branch_names(): void
    {
        $this->fakeUpstream();

        $this->actingAs($this->operator())
            ->get(route('receipts.show', CoreReceipt::NUMBER))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('receipts/show')
                ->where('receipt.number', CoreReceipt::NUMBER)
                ->where('receipt.customerName', 'PT Sentosa Abadi')
                ->where('receipt.paymentName', 'Credit')
                ->where('receipt.statusName', 'New')
                ->has('receipt.lines', 2)
                ->where('receipt.total', 1390000)
                ->where('branchNames', [3 => 'Outlet Kemang', 5 => 'Outlet Senopati']));

        Http::assertSentCount(2);
    }

    #[Test]
    public function the_detail_still_shows_when_the_branch_names_cannot_be_read(): void
    {
        $this->fakeUpstream(branchesFail: true);

        $this->actingAs($this->operator())
            ->get(route('receipts.show', CoreReceipt::NUMBER))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('receipts/show')
                ->where('receipt.number', CoreReceipt::NUMBER)
                ->where('branchNames', []));
    }

    #[Test]
    public function an_unknown_receipt_is_a_404(): void
    {
        Http::fake(['*' => Http::response(CoreReceipt::notFoundResponse(CoreReceipt::PATH.'/'.CoreReceipt::NUMBER), 400)]);

        $this->actingAs($this->operator())->get(route('receipts.show', CoreReceipt::NUMBER))->assertNotFound();
    }

    #[Test]
    public function a_number_that_would_reach_a_literal_vendor_path_never_reaches_the_esb(): void
    {
        Http::fake();

        foreach (['import', rawurlencode('1/2'), '..'] as $number) {
            $this->actingAs($this->operator())->get('/receipts/'.$number)->assertNotFound();
        }

        Http::assertNothingSent();
    }
}
