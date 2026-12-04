<?php

namespace App\Http\Controllers\Finance;

use App\Actions\Receipts\DecideReceipt;
use App\Actions\Receipts\DeleteReceipt;
use App\Http\Controllers\Concerns\HandlesDocumentWrites;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\DecideReceiptRequest;
use Illuminate\Http\RedirectResponse;

/**
 * Authorize / reject / delete a receipt ([ESB-063]), from Receipts or Cash
 * received. The permissions are checked by the form request (decisions) or
 * the route (delete). Every outcome lands where the person can see the
 * receipt as the ERP now has it.
 */
class ReceiptWriteController extends Controller
{
    use HandlesDocumentWrites;

    public function decide(string $number, DecideReceiptRequest $request, DecideReceipt $decide): RedirectResponse
    {
        ReceiptController::assertUsableNumber($number);

        $decision = $request->decision();
        $reason = $request->reason();

        return $this->decisionOutcome(
            'Receipt', 'receipts', $number, $decision,
            fn () => $decide->handle($number, $decision, $reason),
        );
    }

    public function destroy(string $number, DeleteReceipt $delete): RedirectResponse
    {
        ReceiptController::assertUsableNumber($number);

        return $this->deleteOutcome('Receipt', 'receipts', $number, fn () => $delete->handle($number));
    }
}
