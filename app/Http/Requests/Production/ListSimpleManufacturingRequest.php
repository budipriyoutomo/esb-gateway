<?php

namespace App\Http\Requests\Production;

use App\Authorization\Permission;
use App\Domain\Canonical\SimpleManufacturingQuery;
use App\Domain\Canonical\SimpleManufacturingType;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the simple manufacturing list's filters before they reach the
 * ESB ([ESB-054]). Dates are YYYY-MM-DD.
 */
class ListSimpleManufacturingRequest extends BaseFormRequest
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
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SimpleManufacturingQuery::MAX_LIMIT],
            'number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'dateFrom' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'dateTo' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:dateFrom'],
            'branchId' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'typeId' => ['sometimes', 'nullable', 'integer', Rule::enum(SimpleManufacturingType::class)],
            'bomName' => ['sometimes', 'nullable', 'string', 'max:100'],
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

    public function toQuery(): SimpleManufacturingQuery
    {
        return new SimpleManufacturingQuery(
            page: $this->validatedInt('page') ?? 1,
            limit: $this->validatedInt('limit') ?? SimpleManufacturingQuery::DEFAULT_LIMIT,
            number: $this->validatedString('number'),
            dateFrom: $this->validatedString('dateFrom'),
            dateTo: $this->validatedString('dateTo'),
            branchId: $this->validatedInt('branchId'),
            typeId: $this->validatedInt('typeId'),
            bomName: $this->validatedString('bomName'),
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
            'typeId' => $query->typeId,
            'bomName' => $query->bomName,
            'statusId' => $query->statusId,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
