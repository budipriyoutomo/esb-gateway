<?php

namespace App\Actions\TransactionSync;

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
use App\Models\SyncDocument;
use App\Models\SyncDocumentEvent;
use App\Models\SyncRun;
use App\Sync\SyncableDocument;
use App\Sync\SyncDocumentStatus;
use App\Sync\SyncDocumentTypes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Send one pair's ready copies to the target connection
 * (TODO-sync-transaksi.md Phase 4, Usulan §6.5–6.6).
 *
 * The only step of a sync that writes to an ESB. For each ready copy, in
 * source date then number order:
 *
 * - it becomes `sending`, committed, before the create is sent, so no other
 *   run can send it too;
 * - created with a number → `synced`;
 * - refused for the document's own sake (validation, business rule, not
 *   found) → `failed` with the ESB's reasons; the run goes on;
 * - no answer that says what happened (timeout, server error, success without
 *   a number) → `unconfirmed`; the run stops. Never retried: there is no
 *   idempotency key (ADR-021);
 * - refused for a reason every document would share (token, rights,
 *   configuration) → back to `ready`, nothing was created; the run stops.
 *
 * Then B4 "follow the source status": every synced copy the source has
 * authorized, and whose last authorization did not fail, is authorized on
 * the target. A failed authorization leaves the document created, with the
 * reason, for a person in the target to settle.
 *
 * Reads nothing from the source. Writes on behalf of whoever asked for the
 * run: they are the actor in the audit log.
 */
class PushSyncDocuments
{
    /**
     * Creates per run. Each takes up to the ESB timeout, and a run is one
     * queued job; the rest stay ready for the next run.
     */
    public const MAX_DOCUMENTS = 100;

    /**
     * @var array{sent: int, approved: int, failed: int, unconfirmed: int, skipped: int}
     */
    private array $counts;

    public function __construct(
        private readonly EsbAdapters $adapters,
        private readonly SyncDocumentTypes $types,
        private readonly GuardedEsbWrite $guard,
    ) {}

    public function handle(SyncRun $run): void
    {
        $this->counts = ['sent' => 0, 'approved' => 0, 'failed' => 0, 'unconfirmed' => 0, 'skipped' => 0];

        $type = $this->types->for($run->document_type);

        try {
            $target = $this->adapters->for($run->target_connection);

            $ids = $this->pairQuery($run)
                ->where('status', SyncDocumentStatus::Ready)
                ->orderBy('source_date')
                ->orderBy('source_number')
                ->limit(self::MAX_DOCUMENTS)
                ->pluck('id');

            foreach ($ids as $id) {
                $this->sendOne($run, $type, $target, (int) $id);
            }

            $toAuthorize = $this->pairQuery($run)
                ->where('status', SyncDocumentStatus::Synced)
                ->whereNotNull('target_number')
                ->whereNull('last_error')
                ->orderBy('id')
                ->get();

            foreach ($toAuthorize as $document) {
                if ($type->isAuthorizedAtSource($document)) {
                    $this->authorizeOne($run, $type, $target, $document);
                }
            }
        } catch (PushStopped $stopped) {
            $run->stop('Push stopped: '.$stopped->getMessage(), $this->counts);

            return;
        } catch (EsbConfigurationException $exception) {
            $run->stop('Push stopped: '.$exception->getMessage(), $this->counts);

            return;
        }

        $run->finish($this->counts);
    }

    /**
     * @throws PushStopped
     */
    private function sendOne(SyncRun $run, SyncableDocument $type, EsbConnectionScope $target, int $id): void
    {
        $document = $this->claim($run, $id);

        if ($document === null) {
            return;
        }

        /** @var array<string, mixed> $draft */
        $draft = $document->resolved_payload;

        try {
            $number = $this->guard->run(
                'transaction-sync:write:'.$document->id,
                fn (): ?string => $type->create($target, $draft),
                static function (): void {},
            );
        } catch (WriteAlreadyInFlight) {
            $this->release($document);

            throw new PushStopped(sprintf('%s is already being written to %s by another process.', $document->source_number, $run->target_connection));
        } catch (EsbConfigurationException $exception) {
            $this->release($document);

            throw new PushStopped(sprintf('%s: %s', $document->source_number, $exception->getMessage()));
        } catch (EsbException $exception) {
            $this->settleRefusedCreate($run, $document, $exception);

            return;
        }

        if ($number === null) {
            $this->unconfirmed($run, $document, sprintf(
                '%s confirmed the create without a document number, so the document may or may not exist in %s. Look for "[SYNC %s: %s]" in its notes.',
                $run->target_connection, $run->target_connection, $run->source_connection, $document->source_number,
            ), null);

            throw new PushStopped(sprintf('%s was created without a document number in reply.', $document->source_number));
        }

        $document->fill([
            'status' => SyncDocumentStatus::Synced,
            'target_number' => $number,
            'sent_at' => now(),
            'last_error' => null,
        ])->save();

        $this->event($run, $document, 'sent', SyncDocumentStatus::Ready, SyncDocumentStatus::Synced, ['target_number' => $number]);
        $this->audit($run, $document, AuditAction::TransactionSyncDocumentSent, ['target_number' => $number]);
        $this->counts['sent']++;
    }

    /**
     * Mark the copy `sending` before anything is sent, or say why not.
     */
    private function claim(SyncRun $run, int $id): ?SyncDocument
    {
        return DB::transaction(function () use ($run, $id): ?SyncDocument {
            $document = SyncDocument::query()->lockForUpdate()->find($id);

            if ($document === null || $document->status !== SyncDocumentStatus::Ready) {
                return null;
            }

            // The draft was built from another version of the payload (or
            // none): validate again rather than send something stale.
            if ($document->resolved_payload === null || $document->validated_hash !== $document->payload_hash) {
                $this->counts['skipped']++;

                return null;
            }

            $document->fill([
                'status' => SyncDocumentStatus::Sending,
                'sync_run_id' => $run->id,
                'last_error' => null,
            ])->save();

            return $document;
        });
    }

    /**
     * Nothing was created: the copy is ready to send again.
     */
    private function release(SyncDocument $document): void
    {
        $document->fill(['status' => SyncDocumentStatus::Ready])->save();
    }

    /**
     * @throws PushStopped
     */
    private function settleRefusedCreate(SyncRun $run, SyncDocument $document, EsbException $exception): void
    {
        if ($exception->mayHaveBeenApplied()) {
            $this->unconfirmed($run, $document, sprintf(
                'No clear answer from %s (%s), so the document may or may not exist in %s. Look for "[SYNC %s: %s]" in its notes. %s',
                $run->target_connection, $exception->kind(), $run->target_connection,
                $run->source_connection, $document->source_number, $exception->safeMessage(),
            ), $exception);

            throw new PushStopped(sprintf('%s got no clear answer from %s.', $document->source_number, $run->target_connection));
        }

        if ($exception instanceof EsbValidationException
            || $exception instanceof EsbBusinessRejectionException
            || $exception instanceof EsbNotFoundException) {
            $reason = $this->refusalReason($exception);

            $document->fill([
                'status' => SyncDocumentStatus::Failed,
                'last_error' => $reason,
            ])->save();

            $this->event($run, $document, 'failed', SyncDocumentStatus::Ready, SyncDocumentStatus::Failed, ['reason' => $reason]);
            $this->counts['failed']++;

            return;
        }

        // Token, rights or anything else every document would run into.
        $this->release($document);

        throw new PushStopped(sprintf('%s: %s', $document->source_number, $exception->safeMessage()));
    }

    /**
     * @throws PushStopped
     */
    private function authorizeOne(SyncRun $run, SyncableDocument $type, EsbConnectionScope $target, SyncDocument $document): void
    {
        $number = (string) $document->target_number;

        try {
            $this->guard->run(
                'transaction-sync:write:'.$document->id,
                fn () => $type->authorize($target, $number),
                static function (): void {},
            );
        } catch (WriteAlreadyInFlight) {
            return;
        } catch (EsbConfigurationException $exception) {
            throw new PushStopped(sprintf('authorizing %s: %s', $number, $exception->getMessage()));
        } catch (EsbException $exception) {
            if ($exception->mayHaveBeenApplied()) {
                $this->authorizationFailed($run, $document, 'approve_unconfirmed', sprintf(
                    'Created in %s as %s. Whether it was authorized is unknown: %s Check it in %s.',
                    $run->target_connection, $number, $exception->safeMessage(), $run->target_connection,
                ));

                return;
            }

            if ($exception instanceof EsbValidationException
                || $exception instanceof EsbBusinessRejectionException
                || $exception instanceof EsbNotFoundException) {
                $this->authorizationFailed($run, $document, 'approve_failed', sprintf(
                    'Created in %s as %s, but authorizing it was refused: %s',
                    $run->target_connection, $number, $this->refusalReason($exception),
                ));

                return;
            }

            throw new PushStopped(sprintf('authorizing %s: %s', $number, $exception->safeMessage()));
        }

        $document->fill([
            'status' => SyncDocumentStatus::Approved,
            'approved_at' => now(),
        ])->save();

        $this->event($run, $document, 'approved', SyncDocumentStatus::Synced, SyncDocumentStatus::Approved, ['target_number' => $number]);
        $this->audit($run, $document, AuditAction::TransactionSyncDocumentApproved, ['target_number' => $number]);
        $this->counts['approved']++;
    }

    /**
     * The document stays created (`synced`). last_error keeps it out of later
     * authorizations until a person has looked.
     */
    private function authorizationFailed(SyncRun $run, SyncDocument $document, string $event, string $reason): void
    {
        $document->fill(['last_error' => $reason])->save();

        $this->event($run, $document, $event, SyncDocumentStatus::Synced, SyncDocumentStatus::Synced, ['reason' => $reason]);
    }

    private function unconfirmed(SyncRun $run, SyncDocument $document, string $reason, ?EsbException $exception): void
    {
        $document->markUnconfirmed($reason, $run->id, $run->user_id);

        $this->audit($run, $document, AuditAction::TransactionSyncDocumentUnconfirmed, [
            'failure' => $exception?->kind() ?? 'no_document_number',
            'correlation_id' => $exception?->context->correlationId ?? $run->id.':'.$document->id,
        ]);
        $this->counts['unconfirmed']++;
    }

    /**
     * The ESB's own per-field messages where it gave any, which are meant
     * for whoever fills the document in; otherwise the safe summary. Both
     * end with the reference.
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
     * @param  array<string, mixed>  $context
     */
    private function event(SyncRun $run, SyncDocument $document, string $event, SyncDocumentStatus $from, SyncDocumentStatus $to, array $context): void
    {
        SyncDocumentEvent::query()->create([
            'sync_document_id' => $document->id,
            'event' => $event,
            'from_status' => $from->value,
            'to_status' => $to->value,
            'user_id' => $run->user_id,
            'sync_run_id' => $run->id,
            'context' => $context,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function audit(SyncRun $run, SyncDocument $document, AuditAction $action, array $extra): void
    {
        AuditLog::record(
            action: $action,
            auditable: $document,
            actorId: $run->user_id,
            metadata: [
                'document_type' => $document->document_type->value,
                'source_connection' => $document->source_connection,
                'target_connection' => $document->target_connection,
                'source_number' => $document->source_number,
                ...$extra,
            ],
        );
    }

    /**
     * @return Builder<SyncDocument>
     */
    private function pairQuery(SyncRun $run): Builder
    {
        return SyncDocument::query()
            ->where('document_type', $run->document_type)
            ->where('source_connection', $run->source_connection)
            ->where('target_connection', $run->target_connection);
    }
}
