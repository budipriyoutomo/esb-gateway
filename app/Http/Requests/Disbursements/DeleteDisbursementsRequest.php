<?php

namespace App\Http\Requests\Disbursements;

use App\Authorization\Permission;
use App\Domain\Canonical\DisbursementQuery;
use App\Http\Controllers\Disbursements\DisbursementController;
use App\Http\Requests\BaseFormRequest;

/**
 * Delete several disbursements picked on the list ([ESB-038]). At most one
 * list page's worth: the ESB deletes one per call, and the person waits for
 * all of them.
 */
class DeleteDisbursementsRequest extends BaseFormRequest
{
    public const MAX_NUMBERS = DisbursementQuery::MAX_LIMIT;

    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::InvokeEsbOperations, Permission::ManageDisbursements);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'numbers' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_NUMBERS],
            'numbers.*' => ['required', 'string', 'distinct', 'regex:'.DisbursementController::NUMBER],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'numbers.max' => 'Delete at most :max disbursements at a time.',
            'numbers.*.regex' => 'This is not a disbursement number.',
            'numbers.*.distinct' => 'This disbursement is picked twice.',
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
