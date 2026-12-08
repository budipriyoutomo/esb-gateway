<?php

namespace App\Http\Requests\TransactionSync;

use App\Authorization\Permission;
use App\Http\Requests\BaseFormRequest;
use App\Integrations\ESB\Clients\PurchaseRequestClient;

/**
 * Settle an unconfirmed send: the document was found on the target, under
 * this number (TODO-sync-transaksi.md Phase 4).
 */
class MarkSyncDocumentSentRequest extends BaseFormRequest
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
        return [
            // The number is shown and later put in a URL path (authorize):
            // the same shape the adapter accepts from the ESB itself.
            'target_number' => ['required', 'string', 'regex:'.PurchaseRequestClient::NUMBER_PATTERN],
        ];
    }

    public function targetNumber(): string
    {
        return (string) $this->validated('target_number');
    }
}
