<?php

namespace App\Actions\TransactionSync;

use App\Integrations\ESB\EsbAdapters;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\SyncDocument;
use App\Models\SyncDocumentEvent;
use App\Models\SyncRun;
use App\Sync\SyncableDocument;
use App\Sync\SyncDocumentStatus;
use App\Sync\SyncDocumentTypes;
use App\Sync\SyncListItem;
use App\Sync\SyncPullFilter;
use Illuminate\Support\Facades\DB;

/**
 * Pull one run's documents from the source connection into sync_documents
 * (TODO-sync-transaksi.md Phase 2, Usulan §6.1 step 1).
 *
 * Reads only, and only from the source. For each document in the filter:
 *
 * - new: stored as `pulled`;
 * - same content: left alone (its source status is refreshed);
 * - changed, nothing sent yet: the copy is replaced and goes back to `pulled`;
 * - changed after it was sent, or while a send is unsettled: the stored copy
 *   is kept as the evidence of what the target received, and the change is
 *   recorded as an event. A sent copy becomes `changed_at_source`.
 *
 * An ESB failure stops the run; what was pulled before it stays.
 */
class PullSyncDocuments
{
    /**
     * A ceiling on one run: each document costs a detail read, and a run is
     * one queued job. A larger result is refused before any detail is read,
     * with a request to narrow the period.
     */
    public const MAX_DOCUMENTS = 500;

    private const PAGE_SIZE = 100;

    /**
     * @var array{new: int, repulled: int, unchanged: int, source_changed: int}
     */
    private array $counts;

    public function __construct(
        private readonly EsbAdapters $adapters,
        private readonly SyncDocumentTypes $types,
    ) {}

    public function handle(SyncRun $run): void
    {
        $this->counts = ['new' => 0, 'repulled' => 0, 'unchanged' => 0, 'source_changed' => 0];

        $type = $this->types->for($run->document_type);
        $source = $this->adapters->for($run->source_connection);
        $filter = SyncPullFilter::fromArray($run->filters);

        try {
            $items = $this->listAll($type, $source, $filter);

            if ($items === null) {
                $run->stop(sprintf(
                    'The source has more than %d documents for this filter. Narrow the period or pick branches, then pull again.',
                    self::MAX_DOCUMENTS,
                ), $this->counts);

                return;
            }

            foreach ($items as $item) {
                $this->pullOne($run, $type, $source, $item);
            }
        } catch (EsbConfigurationException $exception) {
            $run->stop('Pull stopped: '.$exception->getMessage(), $this->counts);

            return;
        } catch (EsbException $exception) {
            // safeMessage() already ends with the reference.
            $run->stop('Pull stopped: '.$exception->safeMessage(), $this->counts);

            return;
        }

        $run->finish($this->counts);
    }

    /**
     * Every list item for the filter, or null when there are too many.
     *
     * @return list<SyncListItem>|null
     *
     * @throws EsbException
     */
    private function listAll(SyncableDocument $type, EsbConnectionScope $source, SyncPullFilter $filter): ?array
    {
        $items = [];
        $page = 1;

        do {
            $result = $type->listPage($source, $filter, $page, self::PAGE_SIZE);

            if ($result->total > self::MAX_DOCUMENTS) {
                return null;
            }

            array_push($items, ...$result->items);
            $page++;
            // A page can hold none of the pull's documents when the type keeps
            // its rows by branch name (simple transfers, several branches of a
            // transfer request), so an empty page does not end the read. The
            // total is at most MAX_DOCUMENTS, which bounds the pages.
        } while ($result->hasMorePages && $page <= intdiv(self::MAX_DOCUMENTS, self::PAGE_SIZE) + 1);

        // A document listed twice across pages (the list moved while it was
        // read) is pulled once.
        $unique = [];

        foreach ($items as $item) {
            $unique[$item->number] ??= $item;
        }

        return array_values($unique);
    }

    /**
     * @throws EsbException
     */
    private function pullOne(SyncRun $run, SyncableDocument $type, EsbConnectionScope $source, SyncListItem $item): void
    {
        $payload = $type->fetch($source, $item->number);
        $hash = $this->hash($type->fingerprint($payload));

        // The detail was read after the list, so where it says something it
        // is the fresher answer. Canonical documents share these field names.
        $date = $this->stringField($payload, 'date') ?? $item->date;

        $sourceColumns = [
            'source_date' => $date !== null ? substr($date, 0, 10) : null,
            'source_branch_id' => $this->intField($payload, 'branchId') ?? $item->branchId,
            'source_branch_name' => $this->stringField($payload, 'branchName') ?? $item->branchName,
            'source_status_id' => $this->intField($payload, 'statusId') ?? $item->statusId,
            'source_status_name' => $this->stringField($payload, 'statusName') ?? $item->statusName,
        ];

        DB::transaction(function () use ($run, $item, $payload, $hash, $sourceColumns): void {
            $document = SyncDocument::query()
                ->where('document_type', $run->document_type)
                ->where('source_connection', $run->source_connection)
                ->where('target_connection', $run->target_connection)
                ->where('source_number', $item->number)
                ->lockForUpdate()
                ->first();

            if ($document === null) {
                $this->store($run, $item->number, $payload, $hash, $sourceColumns);

                return;
            }

            // Status and branch names move on their own; they are not part of
            // what is sent, so refreshing them is not a change.
            $document->fill($sourceColumns);

            if ($hash === ($document->latest_source_hash ?? $document->payload_hash)) {
                $document->save();
                $this->counts['unchanged']++;

                return;
            }

            if ($document->status->isReplaceable()) {
                $this->replace($run, $document, $payload, $hash);

                return;
            }

            $this->recordSourceChange($run, $document, $payload, $hash);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $sourceColumns
     */
    private function store(SyncRun $run, string $number, array $payload, string $hash, array $sourceColumns): void
    {
        $document = SyncDocument::query()->create([
            'document_type' => $run->document_type,
            'source_connection' => $run->source_connection,
            'target_connection' => $run->target_connection,
            'source_number' => $number,
            ...$sourceColumns,
            'payload' => $payload,
            'payload_hash' => $hash,
            'status' => SyncDocumentStatus::Pulled,
            'pulled_at' => now(),
            'sync_run_id' => $run->id,
        ]);

        $this->event($run, $document, 'pulled', null, SyncDocumentStatus::Pulled);
        $this->counts['new']++;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function replace(SyncRun $run, SyncDocument $document, array $payload, string $hash): void
    {
        $from = $document->status;
        $previousHash = $document->payload_hash;

        $document->fill([
            'payload' => $payload,
            'payload_hash' => $hash,
            'latest_source_hash' => null,
            'status' => SyncDocumentStatus::Pulled,
            'resolved_payload' => null,
            'block_reasons' => null,
            'last_error' => null,
            'validated_at' => null,
            'pulled_at' => now(),
            'sync_run_id' => $run->id,
        ])->save();

        $this->event($run, $document, 'repulled', $from, SyncDocumentStatus::Pulled, ['previous_hash' => $previousHash, 'hash' => $hash]);
        $this->counts['repulled']++;
    }

    /**
     * The target has, or may have, this copy. Keep it; record what the source
     * says now. Only a settled send becomes changed_at_source: an unsettled
     * one (sending, unconfirmed) waits for an operator either way.
     *
     * @param  array<string, mixed>  $payload
     */
    private function recordSourceChange(SyncRun $run, SyncDocument $document, array $payload, string $hash): void
    {
        $from = $document->status;
        $to = $from->isSent() ? SyncDocumentStatus::ChangedAtSource : $from;

        $document->fill([
            'latest_source_hash' => $hash,
            'status' => $to,
        ])->save();

        $this->event($run, $document, 'source_changed', $from, $to, ['hash' => $hash, 'payload' => $payload]);
        $this->counts['source_changed']++;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function event(
        SyncRun $run,
        SyncDocument $document,
        string $event,
        ?SyncDocumentStatus $from,
        ?SyncDocumentStatus $to,
        array $context = [],
    ): void {
        SyncDocumentEvent::query()->create([
            'sync_document_id' => $document->id,
            'event' => $event,
            'from_status' => $from?->value,
            'to_status' => $to?->value,
            'user_id' => $run->user_id,
            'sync_run_id' => $run->id,
            'context' => $context,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function stringField(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function intField(array $payload, string $key): ?int
    {
        $value = $payload[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $fingerprint
     */
    private function hash(array $fingerprint): string
    {
        return hash('sha256', (string) json_encode($fingerprint, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }
}
