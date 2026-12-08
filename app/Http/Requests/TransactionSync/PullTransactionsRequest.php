<?php

namespace App\Http\Requests\TransactionSync;

use App\Authorization\Permission;
use App\Http\Requests\BaseFormRequest;
use App\Integrations\ESB\EsbConnectionName;
use App\Sync\SyncDocumentType;
use App\Sync\SyncPullFilter;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Ask for transactions to be pulled from a source connection
 * (TODO-sync-transaksi.md Phase 2).
 */
class PullTransactionsRequest extends BaseFormRequest
{
    /**
     * The gateway's own ceiling on one pull's period, so one run stays a
     * bounded number of ESB reads (see PullSyncDocuments::MAX_DOCUMENTS).
     */
    public const MAX_PERIOD_DAYS = 31;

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
            // Pulling into the connection it came from would make the sync a
            // copy of a database onto itself.
            'target_connection' => [...$name, 'different:source_connection'],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'branch_ids' => ['sometimes', 'array', 'max:50'],
            'branch_ids.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['date_from', 'date_to'])) {
                    return;
                }

                $from = Carbon::createFromFormat('Y-m-d', (string) $this->input('date_from'));
                $to = Carbon::createFromFormat('Y-m-d', (string) $this->input('date_to'));

                if ($from !== null && $to !== null && $from->diffInDays($to) >= self::MAX_PERIOD_DAYS) {
                    $validator->errors()->add('date_to', sprintf('Pull at most %d days at a time.', self::MAX_PERIOD_DAYS));
                }
            },
            function (Validator $validator): void {
                $type = SyncDocumentType::tryFrom((string) $this->input('document_type'));
                $branchIds = $this->input('branch_ids');

                if ($type !== null && ! $type->filtersByBranch() && is_array($branchIds) && $branchIds !== []) {
                    $validator->errors()->add('branch_ids', sprintf('%s pulls cannot be narrowed to branches: their branches are on the lines.', $type->label()));
                }
            },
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

    public function filter(): SyncPullFilter
    {
        /** @var list<int|string> $branchIds */
        $branchIds = $this->validated('branch_ids', []);

        return new SyncPullFilter(
            dateFrom: (string) $this->validated('date_from'),
            dateTo: (string) $this->validated('date_to'),
            branchIds: array_values(array_unique(array_map('intval', $branchIds))),
        );
    }
}
