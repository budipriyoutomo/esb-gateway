<?php

namespace App\Http\Controllers\CustomerPricelists;

use App\Actions\CustomerPricelists\CustomerPricelistWrites;
use App\Http\Controllers\Concerns\HandlesRecordForms;
use App\Http\Controllers\Controller;
use App\Http\Requests\CustomerPricelists\SaveCustomerPricelistRequest;
use App\Integrations\Contracts\CustomerPricelistSource;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Create customer prices, or change one ([ESB-070], S3). The ERP returns
 * nothing on a create, so it lands on the list. Authorization (esb.invoke
 * + customer-pricelists.manage) is on the routes and the form request.
 */
class CustomerPricelistFormController extends Controller
{
    use HandlesRecordForms;

    /**
     * The vendor's request field names, and the form fields they belong to.
     */
    private const FIELD_MAP = [
        'customerID' => 'customerId',
        'currencyID' => 'currencyId',
        'priceDate' => 'priceDate',
        'expireDate' => 'expireDate',
        'formDetail' => 'lines',
        'productDetailID' => 'lines',
        'price' => 'lines',
    ];

    public function create(): Response
    {
        return Inertia::render('customer-pricelists/form', ['pricelist' => null]);
    }

    public function edit(int $customerPricelistId, CustomerPricelistSource $prices): Response
    {
        $pricelist = $prices->findPrice($customerPricelistId);

        abort_if($pricelist === null, 404);

        return Inertia::render('customer-pricelists/form', ['pricelist' => $pricelist]);
    }

    public function store(SaveCustomerPricelistRequest $request, CustomerPricelistWrites $writes): RedirectResponse
    {
        $draft = $request->toDraft();
        $name = $request->displayName();

        return $this->recordSaveOutcome('Customer pricelist', $name, 'customer-pricelists', null, fn () => $writes->create($draft, $name), self::FIELD_MAP);
    }

    public function update(int $customerPricelistId, SaveCustomerPricelistRequest $request, CustomerPricelistWrites $writes): RedirectResponse
    {
        $draft = $request->toDraft();

        return $this->recordSaveOutcome(
            'Customer price',
            $request->displayName(),
            'customer-pricelists',
            $customerPricelistId,
            fn () => $writes->update($customerPricelistId, $draft),
            self::FIELD_MAP,
        );
    }
}
