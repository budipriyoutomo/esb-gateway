<?php

namespace App\Http\Controllers\PaymentMethods;

use App\Domain\Canonical\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentMethods\ListPaymentMethodsRequest;
use App\Integrations\Contracts\PaymentMethodSource;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The ESB's payment methods, one branch at a time, read-only ([ESB-028]).
 */
class PaymentMethodController extends Controller
{
    public function index(ListPaymentMethodsRequest $request, PaymentMethodSource $source): Response
    {
        $branchCode = $request->branchCode();
        $search = $request->search();
        $paymentMethods = null;
        $notConfigured = false;

        if ($branchCode !== null) {
            try {
                $paymentMethods = $source->listPaymentMethods($branchCode);
            } catch (EsbConfigurationException $exception) {
                // Expected until the POS credential is issued: the page says
                // what is missing rather than failing.
                Log::warning('Payment methods cannot be read', ['reason' => $exception->getMessage()]);
                $notConfigured = true;
            }
        }

        if ($paymentMethods !== null && $search !== null) {
            $paymentMethods = array_values(array_filter(
                $paymentMethods,
                static fn (PaymentMethod $method): bool => $method->matches($search),
            ));
        }

        return Inertia::render('payment-methods/index', [
            'paymentMethods' => $paymentMethods,
            'notConfigured' => $notConfigured,
            'filters' => $request->validatedFilters(),
        ]);
    }
}
