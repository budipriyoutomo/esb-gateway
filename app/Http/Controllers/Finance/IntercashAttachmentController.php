<?php

namespace App\Http\Controllers\Finance;

use App\Actions\Intercash\IntercashAttachments;
use App\Http\Controllers\Concerns\HandlesDocumentWrites;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\AttachIntercashFilesRequest;
use App\Integrations\Contracts\IntercashSource;
use Illuminate\Http\RedirectResponse;

/**
 * Attach files to an intercash transfer, or remove all of them
 * ([ESB-069], S4). Authorization (esb.invoke + intercash.manage) is on the
 * routes and the form request.
 */
class IntercashAttachmentController extends Controller
{
    use HandlesDocumentWrites;

    public function store(
        string $number,
        AttachIntercashFilesRequest $request,
        IntercashSource $transfers,
        IntercashAttachments $attachments,
    ): RedirectResponse {
        $files = $request->attachments();

        // The vendor keeps only the "existing" file ids it is sent, which the
        // detail does not give: attaching while there are attachments would
        // drop them. A read, before the guarded write.
        $transfer = IntercashController::find($number, $transfers);

        if ($transfer->attachments !== []) {
            $this->toast('warning', sprintf(
                'Intercash %s already has attachments, and the ERP would replace them with the new files. Remove the current attachments first, then attach every file again.',
                $number,
            ));

            return redirect()->route('intercash.show', $number);
        }

        return $this->transitionOutcome(
            'Intercash', 'intercash', $number, 'attach files to', 'given new attachments',
            fn () => $attachments->attach($number, $files),
            sprintf(count($files) === 1 ? '%d file was attached to %s.' : '%d files were attached to %s.', count($files), $number),
        );
    }

    public function destroy(string $number, IntercashAttachments $attachments): RedirectResponse
    {
        IntercashController::assertUsableNumber($number);

        return $this->transitionOutcome(
            'Intercash', 'intercash', $number, 'remove the attachments of', 'cleared of attachments',
            fn () => $attachments->delete($number),
            sprintf('Every attachment of %s was removed.', $number),
        );
    }
}
