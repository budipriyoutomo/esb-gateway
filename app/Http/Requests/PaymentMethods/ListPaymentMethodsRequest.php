<?php

namespace App\Http\Requests\PaymentMethods;

use App\Authorization\Permission;
use App\Http\Requests\BaseFormRequest;

/**
 * The branch whose payment methods are read ([ESB-028]) and the gateway's
 * own search. Without a branch the ESB is not called: it requires one.
 */
class ListPaymentMethodsRequest extends BaseFormRequest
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
            'branchCode' => ['sometimes', 'nullable', 'string', 'max:50'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }

    public function branchCode(): ?string
    {
        return $this->validatedString('branchCode');
    }

    public function search(): ?string
    {
        return $this->validatedString('search');
    }

    /**
     * The filters echoed back to the page.
     *
     * @return array<string, string>
     */
    public function validatedFilters(): array
    {
        return array_filter([
            'branchCode' => $this->branchCode(),
            'search' => $this->search(),
        ], static fn (?string $value): bool => $value !== null);
    }
}
