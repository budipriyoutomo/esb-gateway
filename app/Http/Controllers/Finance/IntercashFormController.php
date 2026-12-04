<?php

namespace App\Http\Controllers\Finance;

use App\Actions\Intercash\IntercashForms;
use App\Http\Controllers\Concerns\HandlesRecordForms;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveIntercashRequest;
use App\Integrations\Contracts\IntercashSource;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Create and edit intercash transfers ([ESB-068], S3). Authorization
 * (esb.invoke + intercash.manage) is on the routes and the form request.
 */
class IntercashFormController extends Controller
{
    use HandlesRecordForms;

    /**
     * Vendor request field => form field, for the ERP's field errors
     * (ADR-021). Anything else lands on the form as a whole.
     */
    private const FIELD_MAP = [
        'intercashDate' => 'date',
        'sourceBranchID' => 'sourceBranchId',
        'sourceCoaNo' => 'sourceAccount',
        'sourceCurrencyID' => 'sourceCurrencyId',
        'sourceRate' => 'sourceRate',
        'destinationBranchID' => 'destinationBranchId',
        'destinationCoaNo' => 'destinationAccount',
        'destinationCurrencyID' => 'destinationCurrencyId',
        'destinationRate' => 'destinationRate',
        'amount' => 'amount',
        'otherExpenses' => 'otherExpenses',
        'otherExpensesCoaNo' => 'otherExpensesAccount',
        'additionalInfo' => 'notes',
    ];

    public function create(): Response
    {
        return Inertia::render('intercash/form', ['transfer' => null]);
    }

    public function store(SaveIntercashRequest $request, IntercashForms $forms): RedirectResponse
    {
        $draft = $request->toDraft();

        return $this->recordSaveOutcome(
            'Intercash transfer',
            'of '.$draft->date,
            'intercash',
            null,
            fn (): ?string => $forms->create($draft),
            self::FIELD_MAP,
        );
    }

    public function edit(string $number, IntercashSource $transfers): Response
    {
        return Inertia::render('intercash/form', [
            'transfer' => IntercashController::find($number, $transfers),
        ]);
    }

    public function update(string $number, SaveIntercashRequest $request, IntercashForms $forms): RedirectResponse
    {
        IntercashController::assertUsableNumber($number);

        $draft = $request->toDraft();

        return $this->recordSaveOutcome(
            'Intercash transfer',
            $number,
            'intercash',
            $number,
            fn () => $forms->update($number, $draft),
            self::FIELD_MAP,
        );
    }
}
