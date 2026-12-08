<?php

namespace App\Http\Requests\CustomerPricelists;

use App\Authorization\Permission;
use App\Domain\Canonical\CustomerPricelistQuery;
use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\ListReferenceDataRequest;

/**
 * Validates the customer pricelist filters ([ESB-070]): page, limit, and a
 * customer name and a product name. The vendor documents no free-text
 * search and no active flag.
 */
class ListCustomerPricelistsRequest extends BaseFormRequest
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
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.ListReferenceDataRequest::MAX_LIMIT],
            'customer' => ['sometimes', 'nullable', 'string', 'max:255'],
            'product' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'limit.max' => 'The ERP service accepts at most :max records per page.',
        ];
    }

    public function toQuery(): CustomerPricelistQuery
    {
        return new CustomerPricelistQuery(
            page: $this->page(),
            limit: $this->limit(),
            customer: $this->trimmed('customer'),
            product: $this->trimmed('product'),
        );
    }

    /**
     * @return array<string, int|string>
     */
    public function validatedFilters(): array
    {
        return array_filter([
            'page' => $this->page(),
            'limit' => $this->limit(),
            'customer' => $this->trimmed('customer'),
            'product' => $this->trimmed('product'),
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function page(): int
    {
        return $this->validatedInt('page') ?? 1;
    }

    private function limit(): int
    {
        return $this->validatedInt('limit') ?? ListReferenceDataRequest::DEFAULT_LIMIT;
    }

    private function trimmed(string $key): ?string
    {
        $value = $this->validatedString($key);

        return $value === null || trim($value) === '' ? null : trim($value);
    }
}
