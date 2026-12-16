<?php

namespace App\Http\Controllers\MasterSync;

use App\Actions\MasterSync\SendSyncMaster;
use App\Actions\MasterSync\StartMasterSyncRun;
use App\Actions\MasterSync\SyncMasterSendOutcome;
use App\Audit\AuditAction;
use App\Authorization\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\MasterSync\MasterSyncPairRequest;
use App\Http\Requests\MasterSync\SendManyMasterRecordsRequest;
use App\Http\Requests\MasterSync\SendMasterRecordRequest;
use App\Integrations\ESB\EsbConnectionResolver;
use App\Jobs\CompareSyncMasters;
use App\Jobs\PullSyncMasters;
use App\Models\AuditLog;
use App\Models\SyncMasterRecord;
use App\Models\SyncMasterRecordEvent;
use App\Models\SyncMasterRun;
use App\Sync\Masters\SyncMasterAction;
use App\Sync\Masters\SyncMasterComparison;
use App\Sync\Masters\SyncMasterStatus;
use App\Sync\Masters\SyncMasterStep;
use App\Sync\Masters\SyncMasterType;
use App\Sync\Masters\SyncMasterTypes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Master data sync between two named ESB connections (ADR-036,
 * TODO-master-sync.md).
 *
 * Pull and compare run on the queue and only read. Sending is one record at
 * a time, with the action the operator chose after seeing the comparison,
 * and is the only write. The screens themselves never call an ESB, except
 * the send, which compares the record again right before writing.
 */
class MasterSyncController extends Controller
{
    private const PER_PAGE = 50;

    private const RUN_LIMIT = 20;

    public function index(Request $request, EsbConnectionResolver $resolver): Response
    {
        Gate::authorize(Permission::ViewMasterSync->value);

        $type = SyncMasterType::tryFrom((string) $request->query('type')) ?? SyncMasterType::cases()[0];
        $comparison = (string) $request->query('comparison');
        $comparisonFilter = SyncMasterComparison::tryFrom($comparison);
        $unsentOnly = $comparison === 'pending';

        $records = SyncMasterRecord::query()
            ->where('master_type', $type)
            ->when($comparisonFilter !== null, fn ($query) => $query->where('comparison', $comparisonFilter))
            ->when($unsentOnly, fn ($query) => $query->whereNull('comparison'))
            ->orderBy('source_label')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (SyncMasterRecord $record): array => $this->summary($record));

        $counts = array_fill_keys(array_map(static fn (SyncMasterComparison $case): string => $case->value, SyncMasterComparison::cases()), 0);
        $counts['pending'] = 0;

        foreach (SyncMasterRecord::query()->where('master_type', $type)->selectRaw('comparison, count(*) as aggregate')->groupBy('comparison')->get() as $row) {
            $value = $row->getAttribute('comparison');
            $counts[$value instanceof SyncMasterComparison ? $value->value : 'pending'] = (int) $row->getAttribute('aggregate');
        }

        $runs = SyncMasterRun::query()
            ->with('user:id,name')
            ->where('master_type', $type)
            ->latest('id')
            ->limit(self::RUN_LIMIT)
            ->get();

        return Inertia::render('master-sync/index', [
            'records' => $records,
            'counts' => $counts,
            'filters' => ['type' => $type->value, 'comparison' => $comparisonFilter->value ?? ($unsentOnly ? 'pending' : null)],
            'runs' => $runs->map(fn (SyncMasterRun $run): array => [
                'id' => $run->id,
                'step' => $run->step->value,
                'masterType' => $run->master_type->value,
                'sourceConnection' => $run->source_connection,
                'targetConnection' => $run->target_connection,
                'status' => $run->status->value,
                'counts' => $run->counts ?? [],
                'stoppedReason' => $run->stopped_reason,
                'user' => $run->user?->name,
                'startedAt' => $run->started_at?->toIso8601String(),
                'finishedAt' => $run->finished_at?->toIso8601String(),
            ])->values()->all(),
            'busy' => $runs->contains(fn (SyncMasterRun $run): bool => $run->isRunning()),
            'masterTypes' => SyncMasterTypes::options(),
            'connectionNames' => $resolver->connectionNames(),
            'canRun' => Gate::allows(Permission::RunMasterSync->value),
            'environment' => (string) config('esb.environment'),
        ]);
    }

    /**
     * Queue a pull, followed by a comparison. Reads only.
     */
    public function pull(MasterSyncPairRequest $request, StartMasterSyncRun $start): RedirectResponse
    {
        $type = $request->masterType();

        $run = $start->start(
            SyncMasterStep::Pull,
            $type,
            $request->sourceConnection(),
            $request->targetConnection(),
            [],
            $this->userId(),
            AuditAction::MasterSyncPullRequested,
        );

        if ($run === null) {
            return $this->busy($type);
        }

        PullSyncMasters::dispatch($run->id)->afterCommit();

        $this->toast('success', sprintf(
            'Pulling %s from "%s", then comparing them with "%s". Nothing is sent. This page updates as it runs.',
            $type->plural(),
            $request->sourceConnection(),
            $request->targetConnection(),
        ));

        return redirect()->route('master-sync.index', ['type' => $type->value]);
    }

    /**
     * Queue a comparison of the pair's records with the target. Reads only.
     */
    public function compare(MasterSyncPairRequest $request, StartMasterSyncRun $start): RedirectResponse
    {
        $type = $request->masterType();

        $run = $start->start(
            SyncMasterStep::Compare,
            $type,
            $request->sourceConnection(),
            $request->targetConnection(),
            [],
            $this->userId(),
            AuditAction::MasterSyncCompareRequested,
        );

        if ($run === null) {
            return $this->busy($type);
        }

        CompareSyncMasters::dispatch($run->id)->afterCommit();

        $this->toast('success', sprintf('Comparing %s with "%s". Nothing is sent.', $type->plural(), $request->targetConnection()));

        return redirect()->route('master-sync.index', ['type' => $type->value]);
    }

    public function show(SyncMasterRecord $record): Response
    {
        Gate::authorize(Permission::ViewMasterSync->value);

        $events = $record->events()->with('user:id,name')->orderBy('id')->get();

        return Inertia::render('master-sync/show', [
            'record' => [
                ...$this->summary($record),
                'sourceKey' => $record->source_key,
                'sourceId' => $record->source_id,
                'payload' => $record->payload,
                'draft' => $record->draft,
                'targetSnapshot' => $record->target_snapshot,
                'differences' => $record->differences ?? [],
                'notes' => $record->notes ?? [],
                'blockReasons' => $record->block_reasons ?? [],
                'comparedHash' => $record->compared_hash,
                'lastError' => $record->last_error,
                'chosenAction' => $record->chosen_action?->value,
                'comparedAt' => $record->compared_at?->toIso8601String(),
                'sentAt' => $record->sent_at?->toIso8601String(),
            ],
            'actions' => array_map(
                fn (SyncMasterAction $action): array => $this->describeAction($record, $action),
                $record->availableActions(),
            ),
            'events' => $events->map(fn (SyncMasterRecordEvent $event): array => [
                'id' => $event->id,
                'event' => $event->event,
                'fromStatus' => $event->from_status,
                'toStatus' => $event->to_status,
                'user' => $event->user?->name,
                'runId' => $event->sync_master_run_id,
                'context' => $event->context ?? [],
                'createdAt' => $event->created_at?->toIso8601String(),
            ])->values()->all(),
            'canRun' => Gate::allows(Permission::RunMasterSync->value),
            'environment' => (string) config('esb.environment'),
        ]);
    }

    /**
     * Send one record with the chosen action. The only write to an ESB.
     */
    public function send(SendMasterRecordRequest $request, SyncMasterRecord $record, SendSyncMaster $send): RedirectResponse
    {
        $result = $send->handle($record, $request->action(), $request->comparedHash(), $this->userId());

        $this->toast(match ($result->outcome) {
            SyncMasterSendOutcome::Sent => 'success',
            SyncMasterSendOutcome::Stale, SyncMasterSendOutcome::Busy, SyncMasterSendOutcome::NotAllowed => 'warning',
            default => 'error',
        }, $result->message);

        return redirect()->route('master-sync.show', $record);
    }

    /**
     * Send the ticked records with one action (TODO-master-sync.md M3).
     */
    public function sendMany(SendManyMasterRecordsRequest $request, SendSyncMaster $send): RedirectResponse
    {
        $action = $request->action();
        $target = $request->targetConnection();
        $result = $send->handleMany($request->records(), $action, $request->comparedHashes(), $this->userId());

        $phrases = [
            SyncMasterSendOutcome::Sent->value => '%d sent',
            SyncMasterSendOutcome::Failed->value => '%d refused by '.$target.' (the reason is on the record)',
            SyncMasterSendOutcome::Stale->value => '%d changed since you looked (review it again)',
            SyncMasterSendOutcome::NotAllowed->value => '%d not offered for a bulk '.strtolower($action->label()).' (open it to choose)',
            SyncMasterSendOutcome::Busy->value => '%d not sent: another run is going',
            SyncMasterSendOutcome::Stopped->value => '%d stopped',
            SyncMasterSendOutcome::Unconfirmed->value => '%d unconfirmed',
            'not_sent' => '%d not sent',
        ];

        $parts = [];

        foreach ($phrases as $outcome => $phrase) {
            if ($result->count($outcome) > 0) {
                $parts[] = sprintf($phrase, $result->count($outcome));
            }
        }

        $message = sprintf('%s in %s: %s.', $action->label(), $target, implode(', ', $parts));

        if ($result->stopped()) {
            $message .= sprintf(' Stopped at "%s": %s', $result->stoppedAt, $result->stopReason);
        }

        $sent = $result->count(SyncMasterSendOutcome::Sent);
        $total = array_sum($result->counts);
        $troubled = $result->stopped() || $result->count(SyncMasterSendOutcome::Failed) > 0;

        $this->toast($troubled ? 'error' : ($sent === $total ? 'success' : 'warning'), $message);

        return redirect()->route('master-sync.index', ['type' => $request->masterType()->value]);
    }

    /**
     * An unconfirmed send was checked on the target by a person. The record
     * goes back to `pulled`; the next comparison shows what the target holds.
     */
    public function settle(SyncMasterRecord $record): RedirectResponse
    {
        Gate::authorize(Permission::RunMasterSync->value);

        DB::transaction(function () use ($record): void {
            $locked = SyncMasterRecord::query()->lockForUpdate()->findOrFail($record->id);

            if ($locked->status !== SyncMasterStatus::Unconfirmed) {
                throw ValidationException::withMessages([
                    'record' => 'Only a record whose send is unconfirmed can be settled by hand.',
                ]);
            }

            $locked->fill([
                'status' => SyncMasterStatus::Pulled,
                'comparison' => null,
                'compared_hash' => null,
                'last_error' => null,
            ])->save();

            $locked->recordEvent('marked_checked', SyncMasterStatus::Unconfirmed, SyncMasterStatus::Pulled, $this->userId(), null);

            AuditLog::record(
                action: AuditAction::MasterSyncRecordSettled,
                auditable: $locked,
                metadata: [
                    'master_type' => $locked->master_type->value,
                    'source_connection' => $locked->source_connection,
                    'target_connection' => $locked->target_connection,
                    'source_key' => $locked->source_key,
                ],
            );
        });

        $this->toast('success', sprintf('%s will be compared with "%s" again at the next comparison.', $record->source_label, $record->target_connection));

        return redirect()->route('master-sync.show', $record);
    }

    /**
     * What an action will do, in words, for the confirmation.
     *
     * @return array{action: string, label: string, description: string, warning: string|null}
     */
    private function describeAction(SyncMasterRecord $record, SyncMasterAction $action): array
    {
        $noun = strtolower($record->master_type->label());
        $target = $record->target_connection;
        $targetLabel = $record->target_snapshot['name'] ?? $record->source_label;
        $changes = count($record->differences ?? []);

        if ($action === SyncMasterAction::Update) {
            return [
                'action' => $action->value,
                'label' => sprintf('Update in %s', $target),
                'description' => sprintf(
                    'Overwrites %s "%s" (id %d) in %s with the data from %s. %d field%s below change%s; every other field stays as it is.',
                    $noun,
                    is_string($targetLabel) ? $targetLabel : $record->source_label,
                    (int) $record->target_id,
                    $target,
                    $record->source_connection,
                    $changes,
                    $changes === 1 ? '' : 's',
                    $changes === 1 ? 's' : '',
                ).match ($record->master_type) {
                    SyncMasterType::Supplier => sprintf(' The payment method in %s is kept: it is never copied.', $target),
                    SyncMasterType::DocumentTemplate => sprintf(' Branches, products and cost centers only %s has stay on the template.', $target),
                    default => '',
                },
                'warning' => null,
            ];
        }

        return [
            'action' => $action->value,
            'label' => sprintf('Create in %s', $target),
            'description' => sprintf(
                'Creates a new %s "%s" in %s with the data from %s.',
                $noun,
                $record->source_label,
                $target,
                $record->source_connection,
            ).match ($record->master_type) {
                SyncMasterType::Pricelist => ' It is proposed as a temporary pricelist and authorized at once, so it becomes an active price right away.',
                SyncMasterType::Supplier => sprintf(' The payment method is not copied: set it in %s afterwards.', $target),
                default => '',
            },
            'warning' => $record->comparison === SyncMasterComparison::Different
                ? sprintf(
                    '%s already has %s "%s" (id %d) with the same key. The ERP may refuse the create, or keep both. Choose Update to change that one instead.',
                    $target,
                    $noun,
                    is_string($targetLabel) ? $targetLabel : $record->source_label,
                    (int) $record->target_id,
                )
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(SyncMasterRecord $record): array
    {
        return [
            'id' => $record->id,
            'masterType' => $record->master_type->value,
            'sourceConnection' => $record->source_connection,
            'targetConnection' => $record->target_connection,
            'sourceLabel' => $record->source_label,
            'comparison' => $record->comparison?->value,
            'status' => $record->status->value,
            'targetId' => $record->target_id,
            'differenceCount' => count($record->differences ?? []),
            'actions' => array_map(static fn (SyncMasterAction $action): string => $action->value, $record->availableActions()),
            // What the list shows, sent back with a bulk send (TODO-master-sync.md M3).
            'comparedHash' => $record->compared_hash,
            'pulledAt' => $record->pulled_at?->toIso8601String(),
        ];
    }

    private function busy(SyncMasterType $type): RedirectResponse
    {
        $this->toast('warning', 'A run for this type and connection pair is still going. Wait for it to finish.');

        return redirect()->route('master-sync.index', ['type' => $type->value]);
    }

    private function userId(): ?int
    {
        $id = Auth::id();

        return is_int($id) ? $id : null;
    }
}
