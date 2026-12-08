<?php

namespace App\Http\Controllers\CustomerPricelists;

use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerPricelists\ListCustomerPricelistsRequest;
use App\Integrations\Contracts\CustomerPricelistSource;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Customer prices, list and detail ([ESB-070], S1). A not-found refusal
 * from the ESB is rendered as a 404 by EsbExceptionRenderer.
 */
class CustomerPricelistController extends Controller
{
    public function index(ListCustomerPricelistsRequest $request, CustomerPricelistSource $prices): Response
    {
        $page = $prices->listPrices($request->toQuery());

        return Inertia::render('customer-pricelists/index', [
            'entries' => $page->entries,
            'pagination' => $page->pagination,
            'filters' => $request->validatedFilters(),
        ]);
    }

    public function show(int $customerPricelistId, CustomerPricelistSource $prices): Response
    {
        $pricelist = $prices->findPrice($customerPricelistId);

        abort_if($pricelist === null, 404);

        return Inertia::render('customer-pricelists/show', [
            'pricelist' => $pricelist,
        ]);
    }
}
