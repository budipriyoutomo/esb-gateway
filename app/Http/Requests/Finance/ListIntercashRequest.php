<?php

namespace App\Http\Requests\Finance;

use App\Authorization\Permission;
use App\Domain\Canonical\IntercashQuery;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the intercash list's filters before they reach the ESB
 * ([ESB-066]). Dates are YYYY-MM-DD.
 */
class ListIntercashRequest extends BaseFormRequest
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
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.IntercashQuery::MAX_LIMIT],
            'number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'dateFrom' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'dateTo' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:dateFrom'],
            'sourceBranchId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'destinationBranchId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'statusId' => ['sometimes', 'nullable', 'integer', Rule::in(array_keys(IntercashQuery::STATUSES))],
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

    public function toQuery(): IntercashQuery
    {
        return new IntercashQuery(
            page: $this->validatedInt('page') ?? 1,
            limit: $this->validatedInt('limit') ?? IntercashQuery::DEFAULT_LIMIT,
            number: $this->validatedString('number'),
            dateFrom: $this->validatedString('dateFrom'),
            dateTo: $this->validatedString('dateTo'),
            sourceBranchId: $this->validatedInt('sourceBranchId'),
            destinationBranchId: $this->validatedInt('destinationBranchId'),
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
            'sourceBranchId' => $query->sourceBranchId,
            'destinationBranchId' => $query->destinationBranchId,
            'statusId' => $query->statusId,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
