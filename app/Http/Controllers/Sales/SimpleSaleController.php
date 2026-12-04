<?php

namespace App\Http\Controllers\Sales;

use App\Domain\Canonical\SimpleSale;
use App\Domain\Canonical\SimpleSalePayment;
use App\Domain\Canonical\SimpleSaleQuery;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\ListSimpleSalesRequest;
use App\Integrations\Contracts\SimpleSaleSource;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Simple sales list and detail ([ESB-058]). Authorization (esb.invoke) is
 * on the form request for the list and on the route for the detail.
 */
class SimpleSaleController extends Controller
{
    /**
     * The detail path shares its segment with the vendor's literal /upload
     * and /export-*, so a number must contain a digit.
     */
    public const NUMBER = '/^(?=.*[0-9])[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    public function index(ListSimpleSalesRequest $request, SimpleSaleSource $sales): Response
    {
        $page = $sales->listSales($request->toQuery());

        return Inertia::render('simple-sales/index', [
            'sales' => $page->sales,
            'pagination' => $page->pagination,
            'filters' => $request->validatedFilters(),
            'statuses' => array_map(
                static fn (int $id, string $name): array => ['id' => $id, 'name' => $name],
                array_keys(SimpleSaleQuery::STATUSES),
                SimpleSaleQuery::STATUSES,
            ),
            'payments' => SimpleSalePayment::options(),
        ]);
    }

    public function show(string $number, SimpleSaleSource $sales): Response
    {
        return Inertia::render('simple-sales/show', [
            'sale' => self::find($number, $sales),
        ]);
    }

    /**
     * The sale, or a 404 for an unusable number or one the ERP does not know.
     */
    public static function find(string $number, SimpleSaleSource $sales): SimpleSale
    {
        self::assertUsableNumber($number);

        $sale = $sales->findSale($number);

        abort_if($sale === null, 404);

        return $sale;
    }

    public static function assertUsableNumber(string $number): void
    {
        abort_unless(preg_match(self::NUMBER, $number) === 1, 404);
    }
}
