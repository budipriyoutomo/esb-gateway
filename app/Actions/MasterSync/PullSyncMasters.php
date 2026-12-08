<?php

namespace App\Actions\MasterSync;

use App\Integrations\ESB\EsbAdapters;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\SyncMasterRecord;
use App\Models\SyncMasterRun;
use App\Sync\Masters\SyncableMaster;
use App\Sync\Masters\SyncMasterListItem;
use App\Sync\Masters\SyncMasterStatus;
use App\Sync\Masters\SyncMasterTypes;
use Illuminate\Support\Facades\DB;

/**
 * Pull one run's master records from the source connection into
 * sync_master_records (ADR-036, TODO-master-sync.md Phase M2).
 *
 * Reads only, and only from the source. For each record:
 *
 * - new key: stored as `pulled`;
 * - same content: left alone;
 * - changed: the payload is replaced and the record goes back to `pulled`,
 *   to be compared again, even after it was synced;
 * - changed while a send is unsettled (`sending`, `unconfirmed`): held; the
 *   change is recorded as an event only;
 * - a key the source already gave in this run: the first row is kept and the
 *   later one only counted (`duplicate`) and recorded as an event on it, so
 *   two source rows never take turns as the record.
 *
 * An ESB failure stops the run; what was pulled before it stays.
 */
class PullSyncMasters
{
    /** A ceiling on one run: master lists are read whole. */
    public const MAX_RECORDS = 5000;

    private const PAGE_SIZE = 100;

    /** @var array{new: int, repulled: int, unchanged: int, held: int, duplicate: int} */
    private array $counts;

    /** @var array<string, true> keys pulled in this run */
    private array $seen = [];

    public function __construct(
        private readonly EsbAdapters $adapters,
        private readonly SyncMasterTypes $types,
    ) {}

    public function handle(SyncMasterRun $run): void
    {
        $this->counts = ['new' => 0, 'repulled' => 0, 'unchanged' => 0, 'held' => 0, 'duplicate' => 0];
        $this->seen = [];

        $type = $this->types->for($run->master_type);

        try {
            $source = $this->adapters->for($run->source_connection);
            $items = $this->listAll($type, $source);

            if ($items === null) {
                $run->stop(sprintf('The source has more than %d records of this type.', self::MAX_RECORDS), $this->counts);

                return;
            }

            foreach ($items as $item) {
                $this->pullOne($run, $type, $type->fetch($source, $item), $item);
            }
        } catch (EsbConfigurationException $exception) {
            $run->stop('Pull stopped: '.$exception->getMessage(), $this->counts);

            return;
        } catch (EsbException $exception) {
            $run->stop('Pull stopped: '.$exception->safeMessage(), $this->counts);

            return;
        }

        $run->finish($this->counts);
    }

    /**
     * @return list<SyncMasterListItem>|null null when there are too many
     *
     * @throws EsbException
     */
    private function listAll(SyncableMaster $type, EsbConnectionScope $source): ?array
    {
        $items = [];
        $page = 1;

        do {
            $result = $type->listPage($source, $page, self::PAGE_SIZE);

            if ($result->total > self::MAX_RECORDS) {
                return null;
            }

            array_push($items, ...$result->items);
            $page++;
        } while ($result->hasMorePages && $result->items !== [] && $page <= intdiv(self::MAX_RECORDS, self::PAGE_SIZE) + 1);

        return $items;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function pullOne(SyncMasterRun $run, SyncableMaster $type, array $payload, SyncMasterListItem $item): void
    {
        $key = $type->key($payload);

        if ($key === '') {
            return;
        }

        if (isset($this->seen[$key])) {
            $this->counts['duplicate']++;
            $kept = SyncMasterRecord::query()
                ->where('master_type', $run->master_type)
                ->where('source_connection', $run->source_connection)
                ->where('target_connection', $run->target_connection)
                ->where('source_key', $key)
                ->first();
            $kept?->recordEvent('source_duplicate', $kept->status, $kept->status, $run->user_id, $run->id, ['source_id' => $item->sourceId]);

            return;
        }

        $this->seen[$key] = true;

        $hash = hash('sha256', (string) json_encode($type->fingerprint($payload), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));

        DB::transaction(function () use ($run, $type, $payload, $item, $key, $hash): void {
            $record = SyncMasterRecord::query()
                ->where('master_type', $run->master_type)
                ->where('source_connection', $run->source_connection)
                ->where('target_connection', $run->target_connection)
                ->where('source_key', $key)
                ->lockForUpdate()
                ->first();

            if ($record === null) {
                $record = SyncMasterRecord::query()->create([
                    'master_type' => $run->master_type,
                    'source_connection' => $run->source_connection,
                    'target_connection' => $run->target_connection,
                    'source_key' => $key,
                    'source_id' => $item->sourceId,
                    'source_label' => $type->label($payload),
                    'payload' => $payload,
                    'payload_hash' => $hash,
                    'status' => SyncMasterStatus::Pulled,
                    'pulled_at' => now(),
                    'sync_master_run_id' => $run->id,
                ]);

                $record->recordEvent('pulled', null, SyncMasterStatus::Pulled, $run->user_id, $run->id);
                $this->counts['new']++;

                return;
            }

            if ($hash === $record->payload_hash) {
                $this->counts['unchanged']++;

                return;
            }

            $from = $record->status;

            if (! $from->isSettled()) {
                $record->recordEvent('source_changed', $from, $from, $run->user_id, $run->id, ['hash' => $hash, 'payload' => $payload]);
                $this->counts['held']++;

                return;
            }

            $record->fill([
                'source_id' => $item->sourceId,
                'source_label' => $type->label($payload),
                'payload' => $payload,
                'payload_hash' => $hash,
                'status' => SyncMasterStatus::Pulled,
                'comparison' => null,
                'draft' => null,
                'target_id' => null,
                'target_snapshot' => null,
                'differences' => null,
                'notes' => null,
                'block_reasons' => null,
                'compared_hash' => null,
                'last_error' => null,
                'compared_at' => null,
                'pulled_at' => now(),
                'sync_master_run_id' => $run->id,
            ])->save();

            $record->recordEvent('repulled', $from, SyncMasterStatus::Pulled, $run->user_id, $run->id, ['hash' => $hash]);
            $this->counts['repulled']++;
        });
    }
}
