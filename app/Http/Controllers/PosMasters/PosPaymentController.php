<?php

namespace App\Http\Controllers\PosMasters;

use App\Actions\ClosingRecaps\ListClosingPayments;
use App\Actions\ClosingRecaps\SaveClosingMapping;
use App\Actions\PosMasters\PosPaymentMethods;
use App\Authorization\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\PosMasters\SavePosPaymentNamesRequest;
use App\Http\Requests\PosMasters\StorePosPaymentRequest;
use App\Models\ClosingPaymentMapping;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Payment methods the POS sent, given an ERP account (ADR-045) and the ESB's
 * name for each (ADR-046). The ESB has no create for payment methods, so a
 * new one is pushed under a name the ESB already has. Never calls the ESB.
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
    public function store(StorePosPaymentRequest $request, string $paymentMethod, PosPaymentMethods $methods, SaveClosingMapping $save): RedirectResponse
    {
        $payment = $methods->find($paymentMethod);
        abort_if($payment === null, 404);

        $name = $payment['paymentMethod'];

        if (ClosingPaymentMapping::findFor($name, $request->outletCode()) !== null) {
            throw ValidationException::withMessages([
                'outletCode' => 'This already has an ERP account. Change it on the closing mappings.',
            ]);
        }

        DB::transaction(function () use ($save, $name, $request): void {
            $save->payment($name, $request->outletCode(), $request->values(), $request->user()?->id);
            $save->paymentName($name, $request->esbName(), $request->user()?->id);
        });

        $this->toast('success', sprintf('%s can be sent to the ESB as %s.', $name, $request->esbName()));

        return redirect()->route('pos-masters.payments');
    }

    /**
     * Every method with the ESB's name for it, to fill in together.
     */
    public function names(PosPaymentMethods $methods): Response
    {
        $rows = array_map(static fn (array $row): array => [
            'paymentMethod' => $row['paymentMethod'],
            'esbName' => $row['esbName'],
            'recaps' => $row['recaps'],
        ], $methods->all());

        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['paymentMethod'], $b['paymentMethod']));

        return Inertia::render('pos-masters/payment-names', ['names' => $rows]);
    }

    public function updateNames(SavePosPaymentNamesRequest $request, SaveClosingMapping $save): RedirectResponse
    {
        $changed = DB::transaction(function () use ($request, $save): int {
            $changed = 0;

            foreach ($request->names() as $row) {
                $changed += $save->paymentName($row['paymentMethod'], $row['esbName'], $request->user()?->id) ? 1 : 0;
            }

            return $changed;
        });

        $this->toast('success', sprintf('%d ESB %s changed.', $changed, $changed === 1 ? 'name' : 'names'));

        return redirect()->route('pos-masters.payments');
    }
}
