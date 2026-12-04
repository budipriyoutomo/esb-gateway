<?php

namespace App\Http\Controllers\Sales;

use App\Actions\SimpleSales\DecideSimpleSale;
use App\Actions\SimpleSales\DeleteSimpleSale;
use App\Http\Controllers\Concerns\HandlesDocumentWrites;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\DecideSimpleSaleRequest;
use Illuminate\Http\RedirectResponse;

/**
 * Authorize / reject / delete a simple sale ([ESB-059]). The permissions
 * are checked by the form request (decisions) or the route (delete). Every
 * outcome lands where the person can see the sale as the ERP now has it.
 */
class SimpleSaleWriteController extends Controller
{
    use HandlesDocumentWrites;

    public function decide(string $number, DecideSimpleSaleRequest $request, DecideSimpleSale $decide): RedirectResponse
    {
        SimpleSaleController::assertUsableNumber($number);

        $decision = $request->decision();

        return $this->decisionOutcome(
            'Simple sale', 'simple-sales', $number, $decision,
            fn () => $decide->handle($number, $decision),
        );
    }

    public function destroy(string $number, DeleteSimpleSale $delete): RedirectResponse
    {
        SimpleSaleController::assertUsableNumber($number);

        return $this->deleteOutcome('Simple sale', 'simple-sales', $number, fn () => $delete->handle($number));
    }
}
