<?php

namespace App\Http\Controllers\Sales;

use App\Actions\SimpleSales\SimpleSaleForms;
use App\Domain\Canonical\SimpleSalePayment;
use App\Domain\Canonical\SimpleSaleType;
use App\Http\Controllers\Concerns\HandlesRecordForms;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\SaveSimpleSaleRequest;
use App\Integrations\Contracts\SimpleSaleSource;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Create and edit simple sales ([ESB-060], S3). Authorization (esb.invoke +
 * simple-sales.manage) is on the routes and the form request.
 *
 * An update first reads the sale, outside the guarded write: the replace
 * must carry the sale's VAT facility data, which the form does not edit,
 * and a failed read is never mistaken for an unconfirmed update.
 */
class SimpleSaleFormController extends Controller
{
    use HandlesRecordForms;

    /**
     * Vendor request field => form field, for the ERP's field errors
     * (ADR-021). Anything else lands on the form as a whole.
     */
    private const FIELD_MAP = [
        'simpleProductSalesDate' => 'date',
        'productSalesTypeID' => 'typeId',
        'branchID' => 'branchId',
        'locationID' => 'locationId',
        'customerID' => 'customerId',
        'customerBranchID' => 'customerBranchId',
        'customerAddress' => 'customerAddress',
        'salesRepID' => 'salesRepId',
        'paymentID' => 'paymentId',
        'coaNo' => 'cashAccount',
        'dueDate' => 'dueDays',
        'currencyID' => 'currencyId',
        'rate' => 'rate',
        'vatInvoiceNum' => 'vatInvoiceNumber',
        'externalSalesNumber' => 'externalNumber',
        'footNote' => 'footNote',
        'additionalInfo' => 'notes',
        'simpleProductSalesDetails' => 'lines',
        'simpleProductSalesCosts' => 'costs',
    ];

    public function create(): Response
    {
        return Inertia::render('simple-sales/form', [
            'sale' => null,
            ...$this->options(),
        ]);
    }

    public function store(SaveSimpleSaleRequest $request, SimpleSaleForms $forms): RedirectResponse
    {
        $draft = $request->toDraft();

        return $this->recordSaveOutcome(
            'Simple sale',
            'of '.$draft->date,
            'simple-sales',
            null,
            fn (): ?string => $forms->create($draft),
            self::FIELD_MAP,
        );
    }

    public function edit(string $number, SimpleSaleSource $sales): Response
    {
        return Inertia::render('simple-sales/form', [
            'sale' => SimpleSaleController::find($number, $sales),
            ...$this->options(),
        ]);
    }

    public function update(
        string $number,
        SaveSimpleSaleRequest $request,
        SimpleSaleSource $sales,
        SimpleSaleForms $forms,
    ): RedirectResponse {
        $current = SimpleSaleController::find($number, $sales);
        $draft = $request->toDraft()->withVat($current->vat);

        return $this->recordSaveOutcome(
            'Simple sale',
            $number,
            'simple-sales',
            $number,
            fn () => $forms->update($number, $draft),
            self::FIELD_MAP,
        );
    }

    /**
     * @return array<string, list<array{id: int, name: string}>>
     */
    private function options(): array
    {
        return [
            'types' => SimpleSaleType::options(),
            'payments' => SimpleSalePayment::options(),
        ];
    }
}
