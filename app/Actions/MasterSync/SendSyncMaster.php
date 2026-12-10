<?php

namespace App\Actions\MasterSync;

use App\Actions\Support\GuardedEsbWrite;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Audit\AuditAction;
use App\Integrations\ESB\EsbAdapters;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbBusinessRejectionException;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Exceptions\EsbNotFoundException;
use App\Integrations\ESB\Exceptions\EsbValidationException;
use App\Integrations\ESB\Responses\EsbFieldError;
use App\Models\AuditLog;
use App\Models\SyncMasterRecord;
use App\Models\SyncMasterRun;
use App\Sync\Masters\SyncableMaster;
use App\Sync\Masters\SyncMasterAction;
use App\Sync\Masters\SyncMasterComparison;
use App\Sync\Masters\SyncMasterNotWritten;
use App\Sync\Masters\SyncMasterStatus;
use App\Sync\Masters\SyncMasterStep;
use App\Sync\Masters\SyncMasterTypes;
use App\Sync\Masters\SyncMasterWriteUnconfirmed;
use App\Sync\ReferenceResolver;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Send one master record to the target with the action the operator chose
 * (ADR-036, TODO-master-sync.md Phase M3).
 *
 * The only step of a master sync that writes. Before writing it compares the
 * record again, and refuses if the result is not what the operator saw
 * (`expectedHash`), or if the comparison does not offer the action. Then:
 *
 * - the record becomes `sending`, committed, before the write;
 * - written → `synced`, with the target id;
 * - refused for the record's own sake → `failed`, with the ESB's reasons;
 * - no answer that says what happened, a create without an id, or a
 *   type's own SyncMasterWriteUnconfirmed → `unconfirmed`. Never retried
 *   (ADR-021);
 * - a type's SyncMasterNotWritten (stopped before writing) → back as it was;
 * - refused for a reason every record would share → back as it was.
 */
class SendSyncMaster
{
    private const BUSY = 'Another pull, comparison or send of this type is going. Try again when it has finished.';

    public function __construct(
        private readonly EsbAdapters $adapters,
        private readonly SyncMasterTypes $types,
        private readonly StartMasterSyncRun $start,
        private readonly CompareSyncMasters $compare,
        private readonly GuardedEsbWrite $guard,
    ) {}

    public function handle(SyncMasterRecord $record, SyncMasterAction $action, string $expectedHash, ?int $userId): SyncMasterSendResult
    {
        $run = $this->start->start(
            SyncMasterStep::Send,
            $record->master_type,
            $record->source_connection,
            $record->target_connection,
            ['record_id' => $record->id, 'action' => $action->value],
            $userId,
        );

        if ($run === null) {
            return new SyncMasterSendResult(SyncMasterSendOutcome::Busy, self::BUSY);
        }

        try {
            $result = $this->sendGuarded($run, $record->refresh(), $action, $expectedHash, $this->context($record), false);
        } catch (EsbConfigurationException $exception) {
            $result = new SyncMasterSendResult(SyncMasterSendOutcome::Stopped, $exception->getMessage());
        }

        $counts = [$result->outcome->value => 1];

        if ($result->outcome === SyncMasterSendOutcome::Stopped) {
            $run->stop($result->message, $counts);
        } else {
            $run->finish($counts);
        }

        return $result;
    }

    /**
     * Send several records of one type and pair with one action, in the
     * order given, as one send run (TODO-master-sync.md M3). Each record is
     * compared again and checked against the hash the list showed. A bulk
     * Create goes only to records the target lacks (`new`): a create next to
     * a matching target record is chosen one record at a time. The batch
     * stops at the first send that is unconfirmed, stopped or busy; the
     * records after it are not sent.
     *
     * @param  list<SyncMasterRecord>  $records  All of one type and pair.
     * @param  array<int, string>  $expectedHashes  By record id.
     */
    public function handleMany(array $records, SyncMasterAction $action, array $expectedHashes, ?int $userId): SyncMasterBatchResult
    {
        $first = $records[0] ?? throw new InvalidArgumentException('A batch needs at least one record.');

        foreach ($records as $record) {
            if ($record->master_type !== $first->master_type
                || $record->source_connection !== $first->source_connection
                || $record->target_connection !== $first->target_connection) {
                throw new InvalidArgumentException('A batch holds records of one type and connection pair.');
            }
        }

        $run = $this->start->start(
            SyncMasterStep::Send,
            $first->master_type,
            $first->source_connection,
            $first->target_connection,
            ['record_ids' => array_map(static fn (SyncMasterRecord $record): int => $record->id, $records), 'action' => $action->value],
            $userId,
        );

        if ($run === null) {
            return new SyncMasterBatchResult(['busy' => count($records)], $first->source_label, self::BUSY);
        }

        try {
            $context = $this->context($first);
        } catch (EsbConfigurationException $exception) {
            $run->stop($exception->getMessage(), ['stopped' => count($records)]);

            return new SyncMasterBatchResult(['stopped' => count($records)], $first->source_label, $exception->getMessage());
        }

        $counts = [];
        $stoppedAt = $stopReason = null;

        foreach ($records as $index => $record) {
            $result = $this->sendGuarded($run, $record->refresh(), $action, $expectedHashes[$record->id] ?? '', $context, true);
            $counts[$result->outcome->value] = ($counts[$result->outcome->value] ?? 0) + 1;

            if (in_array($result->outcome, [SyncMasterSendOutcome::Unconfirmed, SyncMasterSendOutcome::Stopped, SyncMasterSendOutcome::Busy], true)) {
                $stoppedAt = $record->source_label;
                $stopReason = $result->message;
                $left = count($records) - $index - 1;

                if ($left > 0) {
                    $counts['not_sent'] = $left;
                }

                break;
            }
        }

        if ($stopReason !== null) {
            $run->stop(sprintf('Stopped at "%s": %s', $stoppedAt, $stopReason), $counts);
        } else {
            $run->finish($counts);
        }

        return new SyncMasterBatchResult($counts, $stoppedAt, $stopReason);
    }

    /**
     * The type and connections a send needs, built once per run.
     *
     * @return array{type: SyncableMaster, target: EsbConnectionScope, resolver: ReferenceResolver}
     *
     * @throws EsbConfigurationException a connection is not configured
     */
    private function context(SyncMasterRecord $record): array
    {
        $source = $this->adapters->for($record->source_connection);
        $target = $this->adapters->for($record->target_connection);

        return [
            'type' => $this->types->for($record->master_type),
            'target' => $target,
            'resolver' => new ReferenceResolver($source, $target),
        ];
    }

    /**
     * @param  array{type: SyncableMaster, target: EsbConnectionScope, resolver: ReferenceResolver}  $context
     */
    private function sendGuarded(SyncMasterRun $run, SyncMasterRecord $record, SyncMasterAction $action, string $expectedHash, array $context, bool $bulk): SyncMasterSendResult
    {
        try {
            return $this->send($run, $record, $action, $expectedHash, $context, $bulk);
        } catch (EsbConfigurationException $exception) {
            return new SyncMasterSendResult(SyncMasterSendOutcome::Stopped, $exception->getMessage());
        } catch (EsbException $exception) {
            // A read during the comparison failed; nothing was written.
            return new SyncMasterSendResult(SyncMasterSendOutcome::Stopped, $exception->safeMessage());
        }
    }

    /**
     * @throws EsbException a read before the write failed
     * @throws EsbConfigurationException
     */
    /**
     * @param  array{type: SyncableMaster, target: EsbConnectionScope, resolver: ReferenceResolver}  $context
     */
    private function send(SyncMasterRun $run, SyncMasterRecord $record, SyncMasterAction $action, string $expectedHash, array $context, bool $bulk): SyncMasterSendResult
    {
        if (! $record->status->isSettled()) {
            return new SyncMasterSendResult(SyncMasterSendOutcome::NotAllowed, sprintf(
                'The last send of %s is not settled. Check %s first.',
                $record->source_label,
                $record->target_connection,
            ));
        }

        $type = $context['type'];
        $target = $context['target'];

        $this->compare->compareOne($record, $type, $context['resolver'], $target, $run);

        if ($record->compared_hash !== $expectedHash) {
            return new SyncMasterSendResult(SyncMasterSendOutcome::Stale, sprintf(
                '%s or %s changed since you looked. Nothing was sent. Review the record again.',
                $record->target_connection,
                $record->source_connection,
            ));
        }

        if (! in_array($action, $record->availableActions(), true)) {
            return new SyncMasterSendResult(SyncMasterSendOutcome::NotAllowed, sprintf(
                '%s is not offered for %s (%s). Nothing was sent.',
                $action->label(),
                $record->source_label,
                $record->comparison?->label() ?? 'not compared',
            ));
        }

        if ($bulk && $action === SyncMasterAction::Create && $record->comparison !== SyncMasterComparison::New) {
            return new SyncMasterSendResult(SyncMasterSendOutcome::NotAllowed, sprintf(
                '%s already has a record with the key of %s. Open it to choose Create or Update. Nothing was sent.',
                $record->target_connection,
                $record->source_label,
            ));
        }

        $before = $record->status;

        if (! $this->claim($run, $record, $action)) {
            return new SyncMasterSendResult(SyncMasterSendOutcome::NotAllowed, 'The record changed while it was being sent. Review it again.');
        }

        /** @var array<string, mixed> $draft */
        $draft = $record->draft;
        $targetId = $record->target_id;

        try {
            // A type's own "not written" / "unconfirmed" come back as values:
            // they are thrown inside the guarded write, and handled here.
            $written = $this->guard->run(
                'master-sync:write:'.$record->id,
                function () use ($type, $target, $action, $draft, $targetId): int|SyncMasterNotWritten|SyncMasterWriteUnconfirmed|null {
                    try {
                        if ($action === SyncMasterAction::Update) {
                            $type->update($target, (int) $targetId, $draft);

                            return $targetId;
                        }

                        return $type->create($target, $draft);
                    } catch (SyncMasterNotWritten|SyncMasterWriteUnconfirmed $outcome) {
                        return $outcome;
                    }
                },
                static function (): void {},
            );
        } catch (WriteAlreadyInFlight) {
            $this->release($record, $before);

            return new SyncMasterSendResult(SyncMasterSendOutcome::Busy, 'This record is already being written by another process.');
        } catch (EsbConfigurationException $exception) {
            $this->release($record, $before);

            return new SyncMasterSendResult(SyncMasterSendOutcome::Stopped, $exception->getMessage());
        } catch (EsbException $exception) {
            return $this->settleRefusal($run, $record, $action, $before, $exception);
        }

        if ($written instanceof SyncMasterNotWritten) {
            $this->release($record, $before);

            return new SyncMasterSendResult(SyncMasterSendOutcome::Stopped, $written->getMessage());
        }

        if ($written instanceof SyncMasterWriteUnconfirmed) {
            $this->unconfirmed($run, $record, $action, $written->getMessage(), null, 'after_write');

            return new SyncMasterSendResult(SyncMasterSendOutcome::Unconfirmed, $written->getMessage());
        }

        $writtenId = $written;

        if ($writtenId === null) {
            $reason = sprintf(
                '%s confirmed the create without an id, so %s may or may not exist there. Look for it in %s, then compare again.',
                $record->target_connection,
                $record->source_label,
                $record->target_connection,
            );
            $this->unconfirmed($run, $record, $action, $reason, null);

            return new SyncMasterSendResult(SyncMasterSendOutcome::Unconfirmed, $reason);
        }

        $record->fill([
            'status' => SyncMasterStatus::Synced,
            'target_id' => $writtenId,
            // What the target holds now; the next comparison says for sure.
            'comparison' => SyncMasterComparison::Same,
            'differences' => [],
            'compared_hash' => null,
            'last_error' => null,
            'sent_at' => now(),
        ])->save();

        $record->recordEvent('sent', SyncMasterStatus::Sending, SyncMasterStatus::Synced, $run->user_id, $run->id, [
            'action' => $action->value,
            'target_id' => $writtenId,
        ]);
        $this->audit($run, $record, AuditAction::MasterSyncRecordSent, ['action' => $action->value, 'target_id' => $writtenId]);

        return new SyncMasterSendResult(SyncMasterSendOutcome::Sent, sprintf(
            '%s: %s in %s (id %d).',
            $record->source_label,
            $action === SyncMasterAction::Create ? 'created' : 'updated',
            $record->target_connection,
            $writtenId,
        ));
    }

    /**
     * Mark the record `sending` before anything is written.
     */
    private function claim(SyncMasterRun $run, SyncMasterRecord $record, SyncMasterAction $action): bool
    {
        return DB::transaction(function () use ($run, $record, $action): bool {
            $locked = SyncMasterRecord::query()->lockForUpdate()->find($record->id);

            if ($locked === null || ! $locked->status->isSettled() || $locked->compared_hash !== $record->compared_hash) {
                return false;
            }

            $record->fill([
                'status' => SyncMasterStatus::Sending,
                'chosen_action' => $action,
                'sync_master_run_id' => $run->id,
            ])->save();

            return true;
        });
    }

    private function release(SyncMasterRecord $record, SyncMasterStatus $before): void
    {
        $record->fill(['status' => $before])->save();
    }

    private function settleRefusal(SyncMasterRun $run, SyncMasterRecord $record, SyncMasterAction $action, SyncMasterStatus $before, EsbException $exception): SyncMasterSendResult
    {
        if ($exception->mayHaveBeenApplied()) {
            $reason = sprintf(
                'No clear answer from %s (%s), so %s may or may not have been written there. Check it in %s, then compare again. %s',
                $record->target_connection,
                $exception->kind(),
                $record->source_label,
                $record->target_connection,
                $exception->safeMessage(),
            );
            $this->unconfirmed($run, $record, $action, $reason, $exception);

            return new SyncMasterSendResult(SyncMasterSendOutcome::Unconfirmed, $reason);
        }

        if ($exception instanceof EsbValidationException
            || $exception instanceof EsbBusinessRejectionException
            || $exception instanceof EsbNotFoundException) {
            $reason = $this->refusalReason($exception);

            $record->fill(['status' => SyncMasterStatus::Failed, 'last_error' => $reason])->save();
            $record->recordEvent('failed', SyncMasterStatus::Sending, SyncMasterStatus::Failed, $run->user_id, $run->id, [
                'action' => $action->value,
                'reason' => $reason,
            ]);

            return new SyncMasterSendResult(SyncMasterSendOutcome::Failed, $reason);
        }

        $this->release($record, $before);

        return new SyncMasterSendResult(SyncMasterSendOutcome::Stopped, $exception->safeMessage());
    }

    private function unconfirmed(SyncMasterRun $run, SyncMasterRecord $record, SyncMasterAction $action, string $reason, ?EsbException $exception, string $failure = 'no_id'): void
    {
        $record->fill(['status' => SyncMasterStatus::Unconfirmed, 'last_error' => $reason])->save();
        $record->recordEvent('unconfirmed', SyncMasterStatus::Sending, SyncMasterStatus::Unconfirmed, $run->user_id, $run->id, [
            'action' => $action->value,
            'reason' => $reason,
        ]);

        $this->audit($run, $record, AuditAction::MasterSyncRecordUnconfirmed, [
            'action' => $action->value,
            'failure' => $exception?->kind() ?? $failure,
            'correlation_id' => $exception?->context->correlationId ?? $run->id.':'.$record->id,
        ]);
    }

    /**
     * The ESB's own per-field messages where it gave any; otherwise the safe
     * summary. Both end with the reference.
     */
    private function refusalReason(EsbException $exception): string
    {
        if ($exception->fieldErrors === []) {
            return $exception->safeMessage();
        }

        $messages = array_map(
            static fn (EsbFieldError $error): string => ($error->field !== null ? $error->field.': ' : '').$error->message,
            $exception->fieldErrors,
        );

        return sprintf('%s (reference: %s)', implode('; ', $messages), $exception->context->correlationId);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function audit(SyncMasterRun $run, SyncMasterRecord $record, AuditAction $action, array $extra): void
    {
        AuditLog::record(
            action: $action,
            auditable: $record,
            actorId: $run->user_id,
            metadata: [
                'master_type' => $record->master_type->value,
                'source_connection' => $record->source_connection,
                'target_connection' => $record->target_connection,
                'source_key' => $record->source_key,
                ...$extra,
            ],
        );
    }
}
