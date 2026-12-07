<?php

namespace App\Http\Controllers\TransactionSync;

use App\Actions\TransactionSync\StartSyncRun;
use App\Audit\AuditAction;
use App\Authorization\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\TransactionSync\PullTransactionsRequest;
use App\Http\Requests\TransactionSync\ValidateTransactionsRequest;
use App\Integrations\ESB\EsbConnectionResolver;
use App\Jobs\PullSyncDocuments;
use App\Jobs\ValidateSyncDocuments;
use App\Models\SyncDocument;
use App\Models\SyncDocumentEvent;
use App\Models\SyncRun;
use App\Sync\SyncDocumentStatus;
use App\Sync\SyncDocumentTypes;
use App\Sync\SyncStep;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Transaction sync between two named ESB connections (ADR-035,
 * TODO-sync-transaksi.md).
 *
 * Phase 2: pull from the source into the gateway, and look at what was
 * pulled. Phase 3: validate the stored copies against the target, and look
 * at what would be sent. Everything shown here comes from the gateway's own
 * tables; the screen never calls an ESB. Stored copies are read-only.
 */
class TransactionSyncController extends Controller
{
    private const PER_PAGE = 50;

    private const RUN_LIMIT = 20;

    public function index(Request $request, EsbConnectionResolver $resolver): Response
    {
        Gate::authorize(Permission::ViewTransactionSync->value);

        $status = SyncDocumentStatus::tryFrom((string) $request->query('status'));

        $documents = SyncDocument::query()
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (SyncDocument $document): array => $this->summary($document));

        $counts = array_fill_keys(SyncDocumentStatus::values(), 0);

        foreach (SyncDocument::query()->selectRaw('status, count(*) as aggregate')->groupBy('status')->get() as $row) {
            $counts[(string) $row->getAttribute('status')->value] = (int) $row->getAttribute('aggregate');
        }

        $runs = SyncRun::query()
            ->with('user:id,name')
            ->latest('id')
            ->limit(self::RUN_LIMIT)
            ->get();

        return Inertia::render('transaction-sync/index', [
            'documents' => $documents,
            'counts' => $counts,
            'filters' => ['status' => $status?->value],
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
            'busy' => $runs->contains(fn (SyncRun $run): bool => $run->isRunning()),
            'documentTypes' => SyncDocumentTypes::options(),
            'connectionNames' => $resolver->connectionNames(),
            'statuses' => SyncDocumentStatus::values(),
            'canRun' => Gate::allows(Permission::RunTransactionSync->value),
        ]);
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
