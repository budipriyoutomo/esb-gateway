<?php

namespace App\Http\Controllers\Finance;

use App\Actions\Receipts\ReceiptAttachments;
use App\Http\Controllers\Concerns\HandlesDocumentWrites;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\AttachReceiptFilesRequest;
use App\Integrations\Contracts\ReceiptSource;
use Illuminate\Http\RedirectResponse;

/**
 * Attach files to a receipt ([ESB-065], S4). Authorization (esb.invoke +
 * receipts.manage) is on the route and the form request.
 */
class ReceiptAttachmentController extends Controller
{
    use HandlesDocumentWrites;

    public function store(
        string $number,
        AttachReceiptFilesRequest $request,
        ReceiptSource $receipts,
        ReceiptAttachments $attachments,
    ): RedirectResponse {
        $files = $request->attachments();

        // The vendor keeps only the "existing" URLs it is sent, whose format
        // is not documented: attaching while there are attachments could drop
        // them. A read, before the guarded write.
        $receipt = ReceiptController::find($number, $receipts);

        if ($receipt->attachments !== []) {
            $this->toast('warning', sprintf(
                'Receipt %s already has attachments, and the ERP would replace them with the new files. Add the files in the ERP.',
                $number,
            ));

            return redirect()->route('receipts.show', $number);
        }

        return $this->transitionOutcome(
            'Receipt', 'receipts', $number, 'attach files to', 'given new attachments',
            fn () => $attachments->attach($number, $files),
            sprintf(count($files) === 1 ? '%d file was attached to %s.' : '%d files were attached to %s.', count($files), $number),
        );
    }
}
