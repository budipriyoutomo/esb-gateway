<?php

namespace App\Http\Controllers\PosMasters;

use App\Actions\ClosingRecaps\ListClosingPayments;
use App\Actions\ClosingRecaps\SaveClosingMapping;
use App\Actions\PosMasters\PosPaymentMethods;
use App\Authorization\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\ClosingRecaps\SaveClosingPaymentMappingRequest;
use App\Models\ClosingPaymentMapping;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Payment methods the POS sent, given an ERP account (ADR-045). The ESB has
 * no create for payment methods, so what is added is the gateway's mapping,
 * which Push Sales sends with the method's name. Never calls the ESB.
 */
class PosPaymentController extends Controller
{
    public function index(Request $request, PosPaymentMethods $methods): Response
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'string', Rule::in(PosPaymentMethods::STATES)],
        ]);
        $filters = array_filter(
            array_map(static fn (mixed $value): string => is_string($value) ? trim($value) : '', $validated),
            static fn (string $value): bool => $value !== '',
        );

        $rows = $methods->all();
        $counts = array_fill_keys(PosPaymentMethods::STATES, 0);

        foreach ($rows as $row) {
            $counts[$row['state']]++;
        }

        return Inertia::render('pos-masters/payments', [
            'canAdd' => $request->user()?->can(Permission::ManageClosingMappings->value) === true,
            'filters' => $filters,
            'counts' => $counts,
            'payments' => array_values(array_filter($rows, static fn (array $row): bool => (! isset($filters['state']) || $row['state'] === $filters['state'])
                && (! isset($filters['search']) || mb_stripos($row['paymentMethod'], $filters['search']) !== false))),
        ]);
    }

    public function create(string $paymentMethod, PosPaymentMethods $methods, ListClosingPayments $payments): Response
    {
        $payment = $methods->find($paymentMethod);
        abort_if($payment === null, 404);

        $taken = array_column($payment['accounts'], 'outletCode');

        return Inertia::render('pos-masters/payment-form', [
            'payment' => $payment,
            'hasDefault' => in_array(null, $taken, true),
            'outlets' => array_values(array_filter(
                $payments->outlets(),
                static fn (array $outlet): bool => ! in_array($outlet['code'], $taken, true),
            )),
        ]);
    }

    /**
     * Adds an account; one already there is changed on the closing mappings.
     */
    public function store(SaveClosingPaymentMappingRequest $request, string $paymentMethod, PosPaymentMethods $methods, SaveClosingMapping $save): RedirectResponse
    {
        $payment = $methods->find($paymentMethod);
        abort_if($payment === null, 404);

        $name = $payment['paymentMethod'];

        if (ClosingPaymentMapping::findFor($name, $request->outletCode()) !== null) {
            throw ValidationException::withMessages([
                'outletCode' => 'This already has an ERP account. Change it on the closing mappings.',
            ]);
        }

        $save->payment($name, $request->outletCode(), $request->values(), $request->user()?->id);

        $this->toast('success', sprintf('ERP account added for %s.', $name));

        return redirect()->route('pos-masters.payments');
    }
}
