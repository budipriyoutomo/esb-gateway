<?php

namespace App\Http\Controllers\TransactionSync;

use App\Actions\TransactionSync\StartSyncRun;
use App\Audit\AuditAction;
use App\Authorization\Permission;
use App\Domain\Canonical\Branch;
use App\Http\Controllers\Controller;
use App\Http\Requests\TransactionSync\MarkSyncDocumentSentRequest;
use App\Http\Requests\TransactionSync\PullTransactionsRequest;
use App\Http\Requests\TransactionSync\ValidateTransactionsRequest;
use App\Integrations\Contracts\PurchaseRequestSource;
use App\Integrations\ESB\EsbAdapters;
use App\Integrations\ESB\EsbConnectionResolver;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Jobs\PullSyncDocuments;
use App\Jobs\PushSyncDocuments;
use App\Jobs\ValidateSyncDocuments;
use App\Models\AuditLog;
use App\Models\SyncDocument;
use App\Models\SyncDocumentEvent;
use App\Models\SyncRun;
use App\Sync\SyncDocumentStatus;
use App\Sync\SyncDocumentType;
use App\Sync\SyncDocumentTypes;
use App\Sync\SyncRunStatus;
use App\Sync\SyncStep;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Transaction sync between two named ESB connections (ADR-035,
 * TODO-sync-transaksi.md).
 *
 * Phase 2: pull from the source into the gateway, and look at what was
 * pulled. Phase 3: validate the stored copies against the target, and look
 * at what would be sent. Phase 4: send to the target, and settle by hand a
 * send whose outcome is unknown. Everything shown here comes from the
 * gateway's own tables; the screen itself never calls an ESB (the queued
 * runs do). A stored copy's payload is never edited.
 */
class TransactionSyncController extends Controller
{
    private const PER_PAGE = 50;

    private const RUN_LIMIT = 20;

    public function index(Request $request, EsbConnectionResolver $resolver, EsbAdapters $adapters): Response
    {
        Gate::authorize(Permission::ViewTransactionSync->value);

        $status = SyncDocumentStatus::tryFrom((string) $request->query('status'));
        // An unknown type shows every type rather than nothing.
        $type = SyncDocumentType::tryFrom((string) $request->query('type'));

        $documents = SyncDocument::query()
            ->when($type !== null, fn ($query) => $query->where('document_type', $type))
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (SyncDocument $document): array => $this->summary($document));

        $counts = array_fill_keys(SyncDocumentStatus::values(), 0);

        foreach (SyncDocument::query()->when($type !== null, fn ($query) => $query->where('document_type', $type))->selectRaw('status, count(*) as aggregate')->groupBy('status')->get() as $row) {
            $counts[(string) $row->getAttribute('status')->value] = (int) $row->getAttribute('aggregate');
        }

        $runs = SyncRun::query()
            ->with('user:id,name')
            ->when($type !== null, fn ($query) => $query->where('document_type', $type))
            ->latest('id')
            ->limit(self::RUN_LIMIT)
            ->get();

        return Inertia::render('transaction-sync/index', [
            'documents' => $documents,
            'counts' => $counts,
            'filters' => ['status' => $status?->value, 'type' => $type?->value],
            'runs' => $runs->map(fn (SyncRun $run): array => [
                'id' => $run->id,
                'step' => $run->step->value,
                'documentType' => $run->document_type->value,
                'sourceConnection' => $run->source_connection,
                'targetConnection' => $run->target_connection,
                'filters' => $run->filters,
                'status' => $run->status->value,
                'counts' => $run->counts ?? [],
                'stoppedReason' => $run->stopped_reason,
                'user' => $run->user?->name,
                'startedAt' => $run->started_at?->toIso8601String(),
                'finishedAt' => $run->finished_at?->toIso8601String(),
            ])->values()->all(),
            // Over every type, not only the one shown: the pull form may
            // start any type.
            'busy' => $type === null
                ? $runs->contains(fn (SyncRun $run): bool => $run->isRunning())
                : SyncRun::query()->where('status', SyncRunStatus::Running)->exists(),
            'documentTypes' => SyncDocumentTypes::options(),
            'connectionNames' => $resolver->connectionNames(),
            'statuses' => SyncDocumentStatus::values(),
            'canRun' => Gate::allows(Permission::RunTransactionSync->value),
            // Named in the send confirmation: a push writes to this
            // environment of the target connection.
            'environment' => (string) config('esb.environment'),
            // The only ESB read this screen makes, and only when the pull
            // form asks for it by name (a partial reload with
            // ?branches_from=): an ordinary visit never calls an ESB.
            'sourceBranches' => Inertia::optional(fn (): ?array => $this->sourceBranches($request, $resolver, $adapters)),
        ]);
    }

    /**
     * The active branches of the connection a pull would read, for the pull
     * form's branch picker. The branch ids are that connection's own, which
     * is what a pull filters on. A failure is shown, not thrown: the rest of
     * the screen stays usable.
     *
     * @return array{connection: string, branches: list<array{id: int, name: string, code: string|null}>, error: string|null}|null
     */
    private function sourceBranches(Request $request, EsbConnectionResolver $resolver, EsbAdapters $adapters): ?array
    {
        if (! Gate::allows(Permission::RunTransactionSync->value)) {
            return null;
        }

        $name = (string) $request->query('branches_from');

        if (! in_array($name, $resolver->connectionNames(), true)) {
            return [
                'connection' => $name,
                'branches' => [],
                'error' => sprintf('Connection "%s" is not set up for this environment.', $name),
            ];
        }

        try {
            $branches = $adapters->for($name)->make(PurchaseRequestSource::class)->listBranches();
        } catch (EsbConfigurationException) {
            return [
                'connection' => $name,
                'branches' => [],
                'error' => sprintf('Connection "%s" is not set up for this environment.', $name),
            ];
        } catch (EsbException $exception) {
            return [
                'connection' => $name,
                'branches' => [],
                'error' => sprintf('Could not read the branches of "%s": %s', $name, $exception->safeMessage()),
            ];
        }

        usort($branches, static fn (Branch $a, Branch $b): int => strcasecmp($a->name, $b->name));

        return [
            'connection' => $name,
            'branches' => array_map(static fn (Branch $branch): array => [
                'id' => $branch->id,
                'name' => $branch->name,
                'code' => $branch->code,
            ], $branches),
            'error' => null,
        ];
    }

    /**
     * Queue a pull. One run per type and connection pair goes at a time, so
     * two clicks cannot race over the same stored copies.
     */
    public function pull(PullTransactionsRequest $request, StartSyncRun $start): RedirectResponse
    {
        $type = $request->documentType();
        $source = $request->sourceConnection();
        $filter = $request->filter();

        $run = $start->start(
            SyncStep::Pull,
            $type,
            $source,
            $request->targetConnection(),
            $filter->toArray(),
            $this->userId(),
            AuditAction::TransactionSyncPullRequested,
        );

        if ($run === null) {
            return $this->busy();
        }

        PullSyncDocuments::dispatch($run->id)->afterCommit();

        $this->toast('success', sprintf(
            'Pulling %s from "%s" for %s to %s. They are validated against "%s" afterwards. This page updates as it runs.',
            strtolower($type->label()).'s',
            $source,
            $filter->dateFrom,
            $filter->dateTo,
            $request->targetConnection(),
        ));

        return redirect()->route('transaction-sync.index');
    }

    /**
     * Queue a validation of the pair's stored copies against the target.
     * Reads only; nothing is sent.
     */
    public function validateDocuments(ValidateTransactionsRequest $request, StartSyncRun $start): RedirectResponse
    {
        $target = $request->targetConnection();

        $run = $start->start(
            SyncStep::Validate,
            $request->documentType(),
            $request->sourceConnection(),
            $target,
            ['refresh_mapping' => $request->refreshMapping()],
            $this->userId(),
            AuditAction::TransactionSyncValidateRequested,
        );

        if ($run === null) {
            return $this->busy();
        }

        ValidateSyncDocuments::dispatch($run->id)->afterCommit();

        $this->toast('success', sprintf(
            $request->refreshMapping()
                ? 'Looking up every branch and template in "%s" again, then validating. Nothing is sent.'
                : 'Validating against "%s". Nothing is sent.',
            $target,
        ));

        return redirect()->route('transaction-sync.index');
    }

    /**
     * Queue a push of the pair's ready copies to the target. The only action
     * on this screen that writes to an ESB.
     */
    public function push(ValidateTransactionsRequest $request, StartSyncRun $start): RedirectResponse
    {
        $target = $request->targetConnection();

        $run = $start->start(
            SyncStep::Push,
            $request->documentType(),
            $request->sourceConnection(),
            $target,
            [],
            $this->userId(),
            AuditAction::TransactionSyncPushRequested,
        );

        if ($run === null) {
            return $this->busy();
        }

        PushSyncDocuments::dispatch($run->id)->afterCommit();

        $this->toast('success', sprintf('Sending ready documents to "%s". This page updates as it runs.', $target));

        return redirect()->route('transaction-sync.index');
    }

    /**
     * An unconfirmed send was found on the target, under this number.
     */
    public function markSent(MarkSyncDocumentSentRequest $request, SyncDocument $document): RedirectResponse
    {
        $number = $request->targetNumber();

        $this->settleUnconfirmed($document, 'sent', function (SyncDocument $document) use ($number): SyncDocumentStatus {
            $document->fill([
                'status' => SyncDocumentStatus::Synced,
                'target_number' => $number,
                'sent_at' => now(),
                'last_error' => null,
            ])->save();

            return SyncDocumentStatus::Synced;
        }, ['target_number' => $number]);

        $this->toast('success', sprintf('%s is recorded as %s in "%s".', $document->source_number, $number, $document->target_connection));

        return redirect()->route('transaction-sync.show', $document);
    }

    /**
     * An unconfirmed send is not on the target: it may be sent again. Back to
     * ready if its draft still matches the payload, else to pulled for a new
     * validation.
     */
    public function markNotSent(SyncDocument $document): RedirectResponse
    {
        Gate::authorize(Permission::RunTransactionSync->value);

        $this->settleUnconfirmed($document, 'not_sent', function (SyncDocument $document): SyncDocumentStatus {
            $stillValid = $document->resolved_payload !== null && $document->validated_hash === $document->payload_hash;
            $to = $stillValid ? SyncDocumentStatus::Ready : SyncDocumentStatus::Pulled;

            $document->fill([
                'status' => $to,
                'last_error' => null,
                ...($stillValid ? [] : ['resolved_payload' => null, 'validated_hash' => null, 'validated_at' => null]),
            ])->save();

            return $to;
        });

        $this->toast('success', sprintf('%s can be sent again.', $document->source_number));

        return redirect()->route('transaction-sync.show', $document);
    }

    public function show(SyncDocument $document): Response
    {
        Gate::authorize(Permission::ViewTransactionSync->value);

        $events = $document->events()->with('user:id,name')->orderBy('id')->get();

        return Inertia::render('transaction-sync/show', [
            'document' => [
                ...$this->summary($document),
                'payload' => $document->payload,
                'resolvedPayload' => $document->resolved_payload,
                'payloadHash' => $document->payload_hash,
                'latestSourceHash' => $document->latest_source_hash,
                'blockReasons' => $document->block_reasons ?? [],
                'lastError' => $document->last_error,
                'validatedAt' => $document->validated_at?->toIso8601String(),
                'sentAt' => $document->sent_at?->toIso8601String(),
            ],
            'events' => $events->map(fn (SyncDocumentEvent $event): array => [
                'id' => $event->id,
                'event' => $event->event,
                'fromStatus' => $event->from_status,
                'toStatus' => $event->to_status,
                'user' => $event->user?->name,
                'runId' => $event->sync_run_id,
                'context' => $event->context ?? [],
                'createdAt' => $event->created_at?->toIso8601String(),
            ])->values()->all(),
            'canRun' => Gate::allows(Permission::RunTransactionSync->value),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(SyncDocument $document): array
    {
        return [
            'id' => $document->id,
            'documentType' => $document->document_type->value,
            'sourceConnection' => $document->source_connection,
            'targetConnection' => $document->target_connection,
            'sourceNumber' => $document->source_number,
            'sourceDate' => $document->source_date?->toDateString(),
            'sourceBranchName' => $document->source_branch_name,
            'sourceStatusName' => $document->source_status_name,
            'status' => $document->status->value,
            'targetNumber' => $document->target_number,
            'pulledAt' => $document->pulled_at?->toIso8601String(),
        ];
    }

    /**
     * @param  'sent'|'not_sent'  $outcome
     * @param  \Closure(SyncDocument): SyncDocumentStatus  $settle
     * @param  array<string, mixed>  $extra
     *
     * @throws ValidationException when the copy is not unconfirmed
     */
    private function settleUnconfirmed(SyncDocument $document, string $outcome, \Closure $settle, array $extra = []): void
    {
        DB::transaction(function () use ($document, $outcome, $settle, $extra): void {
            $locked = SyncDocument::query()->lockForUpdate()->findOrFail($document->id);

            if ($locked->status !== SyncDocumentStatus::Unconfirmed) {
                throw ValidationException::withMessages([
                    'document' => 'Only a document whose send is unconfirmed can be settled by hand.',
                ]);
            }

            $from = $locked->status;
            $to = $settle($locked);

            SyncDocumentEvent::query()->create([
                'sync_document_id' => $locked->id,
                'event' => 'marked_'.$outcome,
                'from_status' => $from->value,
                'to_status' => $to->value,
                'user_id' => $this->userId(),
                'context' => $extra,
            ]);

            AuditLog::record(
                action: AuditAction::TransactionSyncDocumentMarked,
                auditable: $locked,
                metadata: [
                    'document_type' => $locked->document_type->value,
                    'source_connection' => $locked->source_connection,
                    'target_connection' => $locked->target_connection,
                    'source_number' => $locked->source_number,
                    'outcome' => $outcome,
                    ...$extra,
                ],
            );
        });
    }

    private function busy(): RedirectResponse
    {
        $this->toast('warning', 'A run for this type and connection pair is still going. Wait for it to finish.');

        return redirect()->route('transaction-sync.index');
    }

    /**
     * Users have integer keys; the guard's id() is typed wider.
     */
    private function userId(): ?int
    {
        $id = Auth::id();

        return is_int($id) ? $id : null;
    }
}
