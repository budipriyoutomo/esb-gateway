<?php

namespace App\Http\Requests\PosMasters;

use App\Actions\PosMasters\PosMenuItems;
use App\Authorization\Permission;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * The POS masters list: it shows closing recap data beside the ESB's.
 */
class ListPosMastersRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::InvokeEsbOperations, Permission::ViewClosingRecaps);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'state' => ['sometimes', 'nullable', 'string', Rule::in(PosMenuItems::STATES)],
            'refresh' => ['sometimes', 'nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function filters(): array
    {
        return array_filter([
            'search' => trim($this->validatedString('search') ?? ''),
            'state' => $this->validatedString('state') ?? '',
        ], static fn (string $value): bool => $value !== '');
    }

    public function pageNumber(): int
    {
        return $this->validatedInt('page') ?? 1;
    }
}
