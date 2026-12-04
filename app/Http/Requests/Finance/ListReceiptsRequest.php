<?php

namespace App\Http\Requests\Finance;

use App\Authorization\Permission;
use App\Domain\Canonical\ReceiptPayment;
use App\Domain\Canonical\ReceiptQuery;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the receipt list's filters before they reach the ESB
 * ([ESB-062]). Dates are YYYY-MM-DD.
 *
 * The Cash Received routes (cash-received.*) are the same list locked to
 * cash: whatever payment is asked for, paymentID 1 is sent, and no payment
 * filter is echoed back.
 */
class ListReceiptsRequest extends BaseFormRequest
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
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.ReceiptQuery::MAX_LIMIT],
            'number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'dateFrom' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'dateTo' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:dateFrom'],
            'branchId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'customerId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'paymentId' => ['sometimes', 'nullable', 'integer', Rule::enum(ReceiptPayment::class)],
            'statusId' => ['sometimes', 'nullable', 'integer', Rule::in(array_keys(ReceiptQuery::STATUSES))],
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

    /**
     * Whether this is the Cash Received list (or its export).
     */
    public function cashOnly(): bool
    {
        return $this->routeIs('cash-received.*');
    }

    public function toQuery(): ReceiptQuery
    {
        return new ReceiptQuery(
            page: $this->validatedInt('page') ?? 1,
            limit: $this->validatedInt('limit') ?? ReceiptQuery::DEFAULT_LIMIT,
            number: $this->validatedString('number'),
            dateFrom: $this->validatedString('dateFrom'),
            dateTo: $this->validatedString('dateTo'),
            branchId: $this->validatedInt('branchId'),
            customerId: $this->validatedInt('customerId'),
            paymentId: $this->cashOnly() ? ReceiptPayment::Cash->value : $this->validatedInt('paymentId'),
            statusId: $this->validatedInt('statusId'),
        );
    }

    /**
     * The filters echoed back to the page. The locked payment of Cash
     * Received is not a filter the person chose.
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
            'paymentId' => $this->cashOnly() ? null : $query->paymentId,
            'statusId' => $query->statusId,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
