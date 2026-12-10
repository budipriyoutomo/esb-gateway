<?php

namespace App\Http\Requests\MasterSync;

use App\Models\SyncMasterRecord;
use App\Sync\Masters\SyncMasterAction;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Send several master records of one type and pair with one action, each with
 * the comparison the list showed for it (TODO-master-sync.md M3, ADR-036).
 */
class SendManyMasterRecordsRequest extends MasterSyncPairRequest
{
    /** How many records one request may send. Each is compared again first. */
    public const MAX_RECORDS = 50;

    /** @var list<SyncMasterRecord>|null */
    private ?array $records = null;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'action' => ['required', Rule::enum(SyncMasterAction::class)],
            'records' => ['required', 'array', 'min:1', 'max:'.self::MAX_RECORDS],
            'records.*.id' => ['required', 'integer', 'distinct'],
            'records.*.compared_hash' => ['required', 'string', 'size:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'records.max' => sprintf('Send at most %d records at once.', self::MAX_RECORDS),
            'records.required' => 'Tick at least one record.',
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $ids = array_map(static fn (array $row): int => (int) $row['id'], (array) $this->input('records'));

                $found = SyncMasterRecord::query()
                    ->whereKey($ids)
                    ->where('master_type', $this->input('master_type'))
                    ->where('source_connection', $this->input('source_connection'))
                    ->where('target_connection', $this->input('target_connection'))
                    ->get()
                    ->keyBy('id');

                if ($found->count() !== count($ids)) {
                    $validator->errors()->add('records', 'Some ticked records are not of this type and connection pair. Reload the list and tick them again.');

                    return;
                }

                $this->records = array_values(array_map(static fn (int $id): SyncMasterRecord => $found[$id], $ids));
            },
        ];
    }

    public function action(): SyncMasterAction
    {
        return SyncMasterAction::from((string) $this->validated('action'));
    }

    /**
     * The ticked records, in the order given.
     *
     * @return list<SyncMasterRecord>
     */
    public function records(): array
    {
        return $this->records ?? [];
    }

    /**
     * What the list showed for each record, by id.
     *
     * @return array<int, string>
     */
    public function comparedHashes(): array
    {
        $hashes = [];

        foreach ((array) $this->validated('records') as $row) {
            $hashes[(int) $row['id']] = (string) $row['compared_hash'];
        }

        return $hashes;
    }
}
