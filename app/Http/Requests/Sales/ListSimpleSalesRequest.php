<?php

namespace App\Http\Requests\Sales;

use App\Authorization\Permission;
use App\Domain\Canonical\SimpleSalePayment;
use App\Domain\Canonical\SimpleSaleQuery;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the simple sales list's filters before they reach the ESB
 * ([ESB-058]). Dates are YYYY-MM-DD.
 */
class ListSimpleSalesRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::InvokeEsbOperations);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SimpleSaleQuery::MAX_LIMIT],
            'number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'dateFrom' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'dateTo' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:dateFrom'],
            'branchId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'customerId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'paymentId' => ['sometimes', 'nullable', 'integer', Rule::enum(SimpleSalePayment::class)],
            'vatInvoiceNumber' => ['sometimes', 'nullable', 'string', 'max:64'],
            'statusId' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'limit.max' => 'The ERP service accepts at most :max records per page.',
            'dateTo.after_or_equal' => 'The end date must be on or after the start date.',
        ];
    }

    public function toQuery(): SimpleSaleQuery
    {
        return new SimpleSaleQuery(
            page: $this->validatedInt('page') ?? 1,
            limit: $this->validatedInt('limit') ?? SimpleSaleQuery::DEFAULT_LIMIT,
            number: $this->validatedString('number'),
            dateFrom: $this->validatedString('dateFrom'),
            dateTo: $this->validatedString('dateTo'),
            branchId: $this->validatedInt('branchId'),
            customerId: $this->validatedInt('customerId'),
            paymentId: $this->validatedInt('paymentId'),
            vatInvoiceNumber: $this->validatedString('vatInvoiceNumber'),
            statusId: $this->validatedInt('statusId'),
        );
    }

    /**
     * The filters echoed back to the page.
     *
     * @return array<string, int|string>
     */
    public function validatedFilters(): array
    {
        $query = $this->toQuery();

        return array_filter([
            'page' => $query->page,
            'limit' => $query->limit,
            'number' => $query->number,
            'dateFrom' => $query->dateFrom,
            'dateTo' => $query->dateTo,
            'branchId' => $query->branchId,
            'customerId' => $query->customerId,
            'paymentId' => $query->paymentId,
            'vatInvoiceNumber' => $query->vatInvoiceNumber,
            'statusId' => $query->statusId,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
