<?php

namespace App\Actions\MasterSync;

use App\Integrations\ESB\EsbAdapters;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\SyncMasterRecord;
use App\Models\SyncMasterRun;
use App\Sync\Masters\CopiesInactiveRecords;
use App\Sync\Masters\SyncableMaster;
use App\Sync\Masters\SyncFieldDifference;
use App\Sync\Masters\SyncMasterComparison;
use App\Sync\Masters\SyncMasterStatus;
use App\Sync\Masters\SyncMasterTargetRecord;
use App\Sync\Masters\SyncMasterTypes;
use App\Sync\ReferenceResolver;

/**
 * Compare a pair's stored master records with the target (ADR-036,
 * TODO-master-sync.md §0.3, Phase M2).
 *
 * Reads only. For each record whose send is settled, works out what the
 * target holds for its key -- new, same, different, ambiguous -- or why it
 * cannot be sent at all (blocked), and so which actions the operator is
 * offered. Never chooses one.
 */
class CompareSyncMasters
{
    /** @var array{new: int, different: int, same: int, ambiguous: int, blocked: int, skipped: int} */
    private array $counts;

    public function __construct(
        private readonly EsbAdapters $adapters,
        private readonly SyncMasterTypes $types,
    ) {}

    public function handle(SyncMasterRun $run): void
    {
        $this->counts = ['new' => 0, 'different' => 0, 'same' => 0, 'ambiguous' => 0, 'blocked' => 0, 'skipped' => 0];

        $type = $this->types->for($run->master_type);

        try {
            $source = $this->adapters->for($run->source_connection);
            $target = $this->adapters->for($run->target_connection);
            $references = new ReferenceResolver($source, $target);

            $records = SyncMasterRecord::query()
                ->where('master_type', $run->master_type)
                ->where('source_connection', $run->source_connection)
                ->where('target_connection', $run->target_connection)
                ->orderBy('source_label')
                ->get();

            foreach ($records as $record) {
                if (! $record->status->isSettled()) {
                    $this->counts['skipped']++;

                    continue;
                }

                $comparison = $this->compareOne($record, $type, $references, $target, $run);
                $this->counts[$comparison->value]++;
            }
        } catch (EsbConfigurationException $exception) {
            $run->stop('Comparison stopped: '.$exception->getMessage(), $this->counts);

            return;
        } catch (EsbException $exception) {
            $run->stop('Comparison stopped: '.$exception->safeMessage(), $this->counts);

            return;
        }

        $run->finish($this->counts);
    }

    /**
     * Compare one record and store the result. A record that was pulled or
     * failed becomes `compared`; a synced one stays synced.
     *
     * @throws EsbException
     */
    public function compareOne(
        SyncMasterRecord $record,
        SyncableMaster $type,
        ReferenceResolver $references,
        EsbConnectionScope $target,
        SyncMasterRun $run,
    ): SyncMasterComparison {
        $result = [
            'comparison' => SyncMasterComparison::Blocked,
            'draft' => null,
            'target_id' => null,
            'target_snapshot' => null,
            'differences' => null,
            'notes' => null,
            'block_reasons' => null,
        ];

        if (($record->payload['active'] ?? true) === false && ! $type instanceof CopiesInactiveRecords) {
            $result['block_reasons'] = [sprintf(
                '%s is inactive in %s. The sync does not create or change inactive data.',
                $record->source_label,
                $record->source_connection,
            )];
        } else {
            $resolution = $type->resolve($record->payload, $references);

            if (! $resolution->isReady()) {
                $result['block_reasons'] = $resolution->reasons;
            } else {
                /** @var array<string, mixed> $draft */
                $draft = $resolution->draft;
                $result = [...$result, ...$this->match($record, $type, $target, $draft)];
            }
        }

        $hash = self::hashOf($result);
        $from = $record->status;
        $to = $from === SyncMasterStatus::Synced ? $from : SyncMasterStatus::Compared;
        $changed = $hash !== $record->compared_hash || $from !== $to;

        $record->fill([
            ...$result,
            'compared_hash' => $hash,
            'status' => $to,
            'last_error' => $to === SyncMasterStatus::Compared && $from === SyncMasterStatus::Failed ? null : $record->last_error,
            'compared_at' => now(),
        ])->save();

        if ($changed) {
            $record->recordEvent('compared', $from, $to, $run->user_id, $run->id, [
                'comparison' => $result['comparison']->value,
                'target_id' => $result['target_id'],
            ]);
        }

        return $result['comparison'];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     *
     * @throws EsbException
     */
    private function match(SyncMasterRecord $record, SyncableMaster $type, EsbConnectionScope $target, array $draft): array
    {
        $candidates = $type->findOnTarget($target, $record->payload);

        if (count($candidates) > 1) {
            return [
                'comparison' => SyncMasterComparison::Ambiguous,
                'draft' => $draft,
                'block_reasons' => [sprintf(
                    '%s has %d %s with this key: %s. Leave one, then compare again.',
                    $record->target_connection,
                    count($candidates),
                    $record->master_type->plural(),
                    implode(', ', array_map(
                        static fn (SyncMasterTargetRecord $candidate): string => sprintf('%s (id %d)', $candidate->label, $candidate->id),
                        $candidates,
                    )),
                )],
            ];
        }

        if ($candidates === []) {
            return ['comparison' => SyncMasterComparison::New, 'draft' => $draft];
        }

        $match = $candidates[0];
        $differences = array_map(
            static fn (SyncFieldDifference $difference): array => $difference->jsonSerialize(),
            $type->differences($draft, $match),
        );

        return [
            'comparison' => $differences === [] ? SyncMasterComparison::Same : SyncMasterComparison::Different,
            'draft' => $draft,
            'target_id' => $match->id,
            'target_snapshot' => $match->payload,
            'differences' => $differences,
            'notes' => $match->notes === [] ? null : $match->notes,
        ];
    }

    /**
     * Over everything the operator is shown before choosing.
     *
     * @param  array<string, mixed>  $result
     */
    private static function hashOf(array $result): string
    {
        return hash('sha256', (string) json_encode([
            $result['comparison']->value,
            $result['target_id'],
            $result['target_snapshot'],
            $result['differences'],
            $result['draft'],
            $result['block_reasons'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }
}
