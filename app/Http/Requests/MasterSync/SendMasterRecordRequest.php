<?php

namespace App\Http\Requests\MasterSync;

use App\Authorization\Permission;
use App\Http\Requests\BaseFormRequest;
use App\Sync\Masters\SyncMasterAction;
use Illuminate\Validation\Rule;

/**
 * Send one master record with the action the operator chose, and the
 * comparison they saw (ADR-036).
 */
class SendMasterRecordRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::RunMasterSync);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::enum(SyncMasterAction::class)],
            'compared_hash' => ['required', 'string', 'size:64'],
        ];
    }

    public function action(): SyncMasterAction
    {
        return SyncMasterAction::from((string) $this->validated('action'));
    }

    public function comparedHash(): string
    {
        return (string) $this->validated('compared_hash');
    }
}
