<?php

namespace App\Http\Requests\Production;

use App\Authorization\Permission;
use App\Domain\Canonical\ApprovalDecision;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * Authorize or reject a simple manufacturing entry ([ESB-055]). The
 * vendor's reject takes no reason, so none is accepted.
 */
class DecideSimpleManufacturingRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::InvokeEsbOperations, Permission::ApproveSimpleManufacturing);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', Rule::enum(ApprovalDecision::class)],
        ];
    }

    public function decision(): ApprovalDecision
    {
        return ApprovalDecision::from((string) $this->validated('decision'));
    }
}
