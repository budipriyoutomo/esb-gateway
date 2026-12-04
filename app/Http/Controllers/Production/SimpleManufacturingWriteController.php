<?php

namespace App\Http\Controllers\Production;

use App\Actions\SimpleManufacturing\DecideSimpleManufacturing;
use App\Actions\SimpleManufacturing\DeleteSimpleManufacturing;
use App\Http\Controllers\Concerns\HandlesDocumentWrites;
use App\Http\Controllers\Controller;
use App\Http\Requests\Production\DecideSimpleManufacturingRequest;
use Illuminate\Http\RedirectResponse;

/**
 * Authorize / reject / delete a simple manufacturing entry ([ESB-055]). The
 * permissions are checked by the form request (decisions) or the route
 * (delete). Every outcome lands where the person can see the entry as the
 * ERP now has it.
 */
class SimpleManufacturingWriteController extends Controller
{
    use HandlesDocumentWrites;

    public function decide(string $number, DecideSimpleManufacturingRequest $request, DecideSimpleManufacturing $decide): RedirectResponse
    {
        SimpleManufacturingController::assertUsableNumber($number);

        $decision = $request->decision();

        return $this->decisionOutcome(
            'Simple manufacturing', 'simple-manufacturing', $number, $decision,
            fn () => $decide->handle($number, $decision),
        );
    }

    public function destroy(string $number, DeleteSimpleManufacturing $delete): RedirectResponse
    {
        SimpleManufacturingController::assertUsableNumber($number);

        return $this->deleteOutcome('Simple manufacturing', 'simple-manufacturing', $number, fn () => $delete->handle($number));
    }
}
