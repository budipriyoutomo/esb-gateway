<?php

namespace App\Http\Controllers\Production;

use App\Actions\SimpleManufacturing\SimpleManufacturingForms;
use App\Domain\Canonical\SimpleManufacturing;
use App\Domain\Canonical\SimpleManufacturingCosting;
use App\Http\Controllers\Concerns\HandlesRecordForms;
use App\Http\Controllers\Controller;
use App\Http\Requests\Production\SaveSimpleManufacturingRequest;
use App\Integrations\Contracts\SimpleManufacturingSource;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Create and edit simple manufacturing entries ([ESB-056], S3).
 * Authorization (esb.invoke + simple-manufacturing.manage) is on the routes
 * and the form request.
 *
 * The costing variant is the person's choice, defaulted by config: only the
 * one the ERP company's setting allows is accepted, and the ERP says so. An
 * update first reads the entry, outside the guarded write: its type cannot
 * change, and a failed read is never mistaken for an unconfirmed update.
 */
class SimpleManufacturingFormController extends Controller
{
    use HandlesRecordForms;

    /**
     * Vendor request field => form field, for the ERP's field errors
     * (ADR-021). Anything else lands on the form as a whole.
     */
    private const FIELD_MAP = [
        'branchID' => 'branchId',
        'originLocationID' => 'originLocationId',
        'destinationLocationID' => 'destinationLocationId',
        'simpleManufacturingDate' => 'date',
        'bomID' => 'bomId',
        'manufacturingQty' => 'qty',
        'productionOrderQty' => 'qty',
        'qty' => 'qty',
        'additionalInfo' => 'notes',
        'notes' => 'notes',
        'simpleManufacturingResults' => 'outputs',
        'simpleManufacturingMaterials' => 'materials',
    ];

    public function create(): Response
    {
        return Inertia::render('simple-manufacturing/form', [
            'entry' => null,
            'defaultCosting' => SimpleManufacturingCosting::configured()->value,
        ]);
    }

    public function store(SaveSimpleManufacturingRequest $request, SimpleManufacturingForms $forms): RedirectResponse
    {
        $draft = $request->toDraft();

        return $this->recordSaveOutcome(
            'Simple manufacturing',
            'of '.$draft->date,
            'simple-manufacturing',
            null,
            fn (): ?string => $forms->create($draft),
            self::FIELD_MAP,
        );
    }

    public function edit(string $number, SimpleManufacturingSource $entries): Response
    {
        return Inertia::render('simple-manufacturing/form', [
            'entry' => $this->current($number, $entries),
            'defaultCosting' => SimpleManufacturingCosting::configured()->value,
        ]);
    }

    public function update(
        string $number,
        SaveSimpleManufacturingRequest $request,
        SimpleManufacturingSource $entries,
        SimpleManufacturingForms $forms,
    ): RedirectResponse {
        $current = $this->current($number, $entries);

        if ($current->type() !== null && $current->type() !== $request->type()) {
            throw ValidationException::withMessages(['type' => 'The type of an existing entry cannot change.']);
        }

        $draft = $request->toDraft();

        return $this->recordSaveOutcome(
            'Simple manufacturing',
            $number,
            'simple-manufacturing',
            $number,
            fn () => $forms->update($number, $draft),
            self::FIELD_MAP,
        );
    }

    private function current(string $number, SimpleManufacturingSource $entries): SimpleManufacturing
    {
        SimpleManufacturingController::assertUsableNumber($number);

        $entry = $entries->findEntry($number);

        abort_if($entry === null, 404);

        return $entry;
    }
}
