<?php

namespace App\Http\Controllers\Customers;

use App\Actions\Customers\CustomerWrites;
use App\Http\Controllers\Concerns\HandlesRecordForms;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customers\SaveCustomerRequest;
use App\Integrations\Contracts\CustomerSource;
use App\Support\CustomerGreetings;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Create and edit customers ([ESB-074]). Authorization (esb.invoke +
 * customers.manage) is on the routes and the form request; the outcomes are
 * HandlesRecordForms'.
 */
class CustomerFormController extends Controller
{
    use HandlesRecordForms;

    /**
     * The vendor's request field names, and the form fields they belong to.
     */
    private const FIELD_MAP = [
        'customerName' => 'name',
        'customerCode' => 'code',
        'customerCategoryID' => 'categoryId',
        'paymentID' => 'paymentId',
        'paymentDueDays' => 'paymentDueDays',
        'salesRepID' => 'salesRepId',
        'receivableCoaNo' => 'receivableCoaNo',
        'vatSubject' => 'vatSubject',
        'lockVAT' => 'lockVat',
        'NPWP' => 'npwp',
        'customerTaxName' => 'taxName',
        'address' => 'address',
        'city' => 'city',
        'phone1' => 'phone1',
        'customerPic' => 'pics',
        'customerBranch' => 'branches',
        'customerBank' => 'banks',
        'customerTax' => 'taxAddress',
    ];

    public function create(): Response
    {
        return Inertia::render('customers/form', [
            'customer' => null,
            'greetings' => CustomerGreetings::options(),
        ]);
    }

    public function edit(int $customerId, CustomerSource $customers): Response
    {
        $customer = $customers->findCustomer($customerId);

        abort_if($customer === null, 404);

        return Inertia::render('customers/form', [
            'customer' => $customer,
            'greetings' => CustomerGreetings::options(),
        ]);
    }

    public function store(SaveCustomerRequest $request, CustomerWrites $writes): RedirectResponse
    {
        $draft = $request->toDraft();

        return $this->recordSaveOutcome('Customer', $draft->name, 'customers', null, fn () => $writes->create($draft), self::FIELD_MAP);
    }

    public function update(int $customerId, SaveCustomerRequest $request, CustomerWrites $writes): RedirectResponse
    {
        $draft = $request->toDraft();

        return $this->recordSaveOutcome('Customer', $draft->name, 'customers', $customerId, fn () => $writes->update($customerId, $draft), self::FIELD_MAP);
    }
}
