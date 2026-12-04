<?php

namespace App\Http\Controllers\Finance;

use App\Actions\Receipts\ReceiptForms;
use App\Http\Controllers\Concerns\HandlesRecordForms;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\SaveReceiptRequest;
use App\Integrations\Contracts\LookupSource;
use App\Integrations\Contracts\ReceiptSource;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Create and edit receipts ([ESB-064], S3). Authorization (esb.invoke +
 * receipts.manage) is on the routes and the form request. The Cash received
 * form is the same form with the payment locked to cash on the page; the
 * request still checks what is sent.
 */
class ReceiptFormController extends Controller
{
    use HandlesRecordForms;

    /**
     * Vendor request field => form field, for the ERP's field errors
     * (ADR-021). Anything else lands on the form as a whole.
     */
    private const FIELD_MAP = [
        'receiptDate' => 'date',
        'branchID' => 'branchId',
        'currencyID' => 'currencyId',
        'rate' => 'rate',
        'paymentID' => 'paymentId',
        'receiptCoa' => 'cashAccount',
        'customerID' => 'customerId',
        'creditTerm' => 'creditTermDays',
        'reference' => 'reference',
        'additionalInfo' => 'notes',
        'receiptDetail' => 'lines',
    ];

    public function create(): Response
    {
        return $this->form(cashOnly: false);
    }

    public function createCash(): Response
    {
        return $this->form(cashOnly: true);
    }

    public function store(SaveReceiptRequest $request, ReceiptForms $forms): RedirectResponse
    {
        $draft = $request->toDraft();

        return $this->recordSaveOutcome(
            'Receipt',
            'of '.$draft->date,
            'receipts',
            null,
            fn (): ?string => $forms->create($draft),
            self::FIELD_MAP,
        );
    }

    public function edit(string $number, ReceiptSource $receipts, LookupSource $lookups): Response
    {
        $receipt = ReceiptController::find($number, $receipts);

        return Inertia::render('receipts/form', [
            'receipt' => $receipt,
            'cashOnly' => false,
            'branchNames' => ReceiptController::branchNames($receipt, $lookups),
        ]);
    }

    public function update(string $number, SaveReceiptRequest $request, ReceiptForms $forms): RedirectResponse
    {
        ReceiptController::assertUsableNumber($number);

        $draft = $request->toDraft();

        return $this->recordSaveOutcome(
            'Receipt',
            $number,
            'receipts',
            $number,
            fn () => $forms->update($number, $draft),
            self::FIELD_MAP,
        );
    }

    private function form(bool $cashOnly): Response
    {
        return Inertia::render('receipts/form', [
            'receipt' => null,
            'cashOnly' => $cashOnly,
            'branchNames' => [],
        ]);
    }
}
