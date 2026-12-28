<?php

namespace App\Http\Requests\Production;

use App\Authorization\Permission;
use App\Domain\Canonical\SimpleManufacturingQuery;
use App\Http\Controllers\Production\SimpleManufacturingController;
use App\Http\Requests\BaseFormRequest;

/**
 * Delete several simple manufacturing entries picked on the list ([ESB-055]). At most one
 * list page's worth: the ESB deletes one per call, and the person waits for
 * all of them.
 */
class DeleteSimpleManufacturingsRequest extends BaseFormRequest
{
    public const MAX_NUMBERS = SimpleManufacturingQuery::MAX_LIMIT;

    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::InvokeEsbOperations, Permission::ManageSimpleManufacturing);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'numbers' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_NUMBERS],
            'numbers.*' => ['required', 'string', 'distinct', 'regex:'.SimpleManufacturingController::NUMBER],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'numbers.max' => 'Delete at most :max simple manufacturing entries at a time.',
            'numbers.*.regex' => 'This is not a simple manufacturing number.',
            'numbers.*.distinct' => 'This entry is picked twice.',
        ];
    }

    /**
     * @return list<string>
     */
    public function numbers(): array
    {
        /** @var list<string> $numbers */
        $numbers = $this->validated('numbers');

        return $numbers;
    }
}
