<?php

namespace App\Http\Controllers\Disbursements;

use App\Actions\Disbursements\DecideDisbursement;
use App\Actions\Disbursements\DeletedDisbursements;
use App\Actions\Disbursements\DeleteDisbursement;
use App\Actions\Disbursements\DeleteDisbursements;
use App\Http\Controllers\Concerns\HandlesDocumentWrites;
use App\Http\Controllers\Controller;
use App\Http\Requests\Disbursements\DecideDisbursementRequest;
use App\Http\Requests\Disbursements\DeleteDisbursementsRequest;
use Illuminate\Http\RedirectResponse;

/**
 * Authorize / reject / delete a disbursement ([ESB-038]). The permissions
 * are checked by the form request (decisions) or the route (delete). Every
 * outcome lands where the person can see the disbursement as the ERP now
 * has it.
 */
class DisbursementWriteController extends Controller
{
    use HandlesDocumentWrites;

    public function decide(string $number, DecideDisbursementRequest $request, DecideDisbursement $decide): RedirectResponse
    {
        DisbursementController::assertUsableNumber($number);

        $decision = $request->decision();

        return $this->decisionOutcome(
            'Disbursement', 'disbursements', $number, $decision,
            fn () => $decide->handle($number, $decision, $request->reason()),
        );
    }

    public function destroy(string $number, DeleteDisbursement $delete): RedirectResponse
    {
        DisbursementController::assertUsableNumber($number);

        return $this->deleteOutcome('Disbursement', 'disbursements', $number, fn () => $delete->handle($number));
    }

    /**
     * Delete the disbursements picked on the list, one ESB call each, and
     * land back on the list page (with its filters) the person came from.
     */
    public function destroyMany(DeleteDisbursementsRequest $request, DeleteDisbursements $delete): RedirectResponse
    {
        $result = $delete->handle($request->numbers());

        $this->toast(...$this->bulkDeleteToast($result));

        $index = route('disbursements.index');
        $previous = url()->previous();

        return redirect()->to(
            $previous === $index || str_starts_with($previous, $index.'?') ? $previous : $index,
        );
    }

    /**
     * @return array{0: 'success'|'warning'|'error', 1: string} toast type and message
     */
    private function bulkDeleteToast(DeletedDisbursements $result): array
    {
        $total = $result->total();
        $deleted = count($result->deleted);

        if ($result->allDeleted()) {
            return ['success', $total === 1
                ? sprintf('Disbursement %s was deleted.', $result->deleted[0])
                : sprintf('%d disbursements were deleted.', $total)];
        }

        $parts = [$deleted === 0
            ? sprintf('None of the %d disbursement%s was deleted.', $total, $total === 1 ? '' : 's')
            : sprintf('%d of %d disbursements were deleted.', $deleted, $total)];

        if ($result->failed !== []) {
            $parts[] = count($result->failed) === 1
                ? sprintf('Could not delete %s. %s', array_key_first($result->failed), reset($result->failed))
                : sprintf('Could not delete %s.', implode(', ', array_keys($result->failed)));
        }

        if ($result->unconfirmed !== []) {
            $parts[] = sprintf(
                'The ERP did not confirm deleting %s. %s may or may not be gone -- check the list before trying again. (reference: %s)',
                implode(', ', array_keys($result->unconfirmed)),
                count($result->unconfirmed) === 1 ? 'It' : 'They',
                implode(', ', $result->unconfirmed),
            );
        }

        if ($result->inFlight !== []) {
            $parts[] = sprintf(
                '%s %s still being changed -- check %s before trying again.',
                implode(', ', $result->inFlight),
                count($result->inFlight) === 1 ? 'is' : 'are',
                count($result->inFlight) === 1 ? 'it' : 'them',
            );
        }

        $nothingHappened = $deleted === 0 && $result->unconfirmed === [] && $result->inFlight === [];

        return [$nothingHappened ? 'error' : 'warning', implode(' ', $parts)];
    }
}
