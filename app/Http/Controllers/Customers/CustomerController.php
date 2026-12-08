<?php

namespace App\Http\Controllers\Customers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customers\ListCustomersRequest;
use App\Integrations\Contracts\CustomerSource;
use App\Support\CustomerGreetings;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Customer list and detail ([ESB-074]). A not-found refusal from the ESB is
 * rendered as a 404 by EsbExceptionRenderer.
 */
class CustomerController extends Controller
{
    public function index(ListCustomersRequest $request, CustomerSource $customers): Response
    {
        $page = $customers->listCustomers($request->toQuery());

        return Inertia::render('customers/index', [
            'customers' => $page->customers,
            'pagination' => $page->pagination,
            'filters' => $request->validatedFilters(),
        ]);
    }

    public function show(int $customerId, CustomerSource $customers): Response
    {
        $customer = $customers->findCustomer($customerId);

        abort_if($customer === null, 404);

        return Inertia::render('customers/show', [
            'customer' => $customer,
            'greetings' => CustomerGreetings::options(),
        ]);
    }
}
