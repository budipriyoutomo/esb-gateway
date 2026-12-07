<?php

namespace App\Http\Requests\TransactionSync;

use App\Authorization\Permission;
use App\Http\Requests\BaseFormRequest;
use App\Integrations\ESB\EsbConnectionName;
use App\Sync\SyncDocumentType;
use Illuminate\Validation\Rule;

/**
 * Ask for a pair's stored copies to be validated against the target again
 * (TODO-sync-transaksi.md Phase 3).
 */
class ValidateTransactionsRequest extends BaseFormRequest
{
    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::RunTransactionSync);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $name = ['required', 'string', 'regex:'.EsbConnectionName::PATTERN];

        return [
            'document_type' => ['required', Rule::enum(SyncDocumentType::class)],
            'source_connection' => $name,
            'target_connection' => [...$name, 'different:source_connection'],
            'refresh_mapping' => ['sometimes', 'boolean'],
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

    public function documentType(): SyncDocumentType
    {
        return SyncDocumentType::from((string) $this->validated('document_type'));
    }

    public function sourceConnection(): string
    {
        return (string) $this->validated('source_connection');
    }

    public function targetConnection(): string
    {
        return (string) $this->validated('target_connection');
    }

    public function refreshMapping(): bool
    {
        return $this->boolean('refresh_mapping');
    }
}
