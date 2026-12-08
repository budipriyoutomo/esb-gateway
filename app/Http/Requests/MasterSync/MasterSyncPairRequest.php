<?php

namespace App\Http\Requests\MasterSync;

use App\Authorization\Permission;
use App\Http\Requests\BaseFormRequest;
use App\Integrations\ESB\EsbConnectionName;
use App\Sync\Masters\SyncMasterType;
use Illuminate\Validation\Rule;

/**
 * A master type and a connection pair, for a pull or a comparison
 * (ADR-036). Both only read.
 */
class MasterSyncPairRequest extends BaseFormRequest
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
        $name = ['required', 'string', 'regex:'.EsbConnectionName::PATTERN];

        return [
            'master_type' => ['required', Rule::enum(SyncMasterType::class)],
            'source_connection' => $name,
            'target_connection' => [...$name, 'different:source_connection'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target_connection.different' => 'The target must be a different connection from the source.',
        ];
    }

    public function masterType(): SyncMasterType
    {
        return SyncMasterType::from((string) $this->validated('master_type'));
    }

    public function sourceConnection(): string
    {
        return (string) $this->validated('source_connection');
    }

    public function targetConnection(): string
    {
        return (string) $this->validated('target_connection');
    }
}
