<?php

namespace App\Http\Controllers\Finance;

use App\Actions\Intercash\DecideIntercash;
use App\Actions\Intercash\DeleteIntercash;
use App\Http\Controllers\Concerns\HandlesDocumentWrites;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\DecideIntercashRequest;
use Illuminate\Http\RedirectResponse;

/**
 * Authorize / reject / delete an intercash transfer ([ESB-067]). The
 * permissions are checked by the form request (decisions) or the route
 * (delete). Every outcome lands where the person can see the transfer as
 * the ERP now has it.
 */
class IntercashWriteController extends Controller
{
    use HandlesDocumentWrites;

    public function decide(string $number, DecideIntercashRequest $request, DecideIntercash $decide): RedirectResponse
    {
        IntercashController::assertUsableNumber($number);

        $decision = $request->decision();

        return $this->decisionOutcome(
            'Intercash', 'intercash', $number, $decision,
            fn () => $decide->handle($number, $decision),
        );
    }

    public function destroy(string $number, DeleteIntercash $delete): RedirectResponse
    {
        IntercashController::assertUsableNumber($number);

        return $this->deleteOutcome('Intercash', 'intercash', $number, fn () => $delete->handle($number));
    }
}
