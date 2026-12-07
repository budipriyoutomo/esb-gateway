<?php

namespace App\Actions\TransactionSync;

use App\Integrations\ESB\EsbAdapters;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\SyncDocument;
use App\Models\SyncDocumentEvent;
use App\Models\SyncRun;
use App\Sync\ReferenceResolver;
use App\Sync\SyncDocumentStatus;
use App\Sync\SyncDocumentTypes;
use App\Sync\SyncResolution;
use Illuminate\Support\Facades\DB;

/**
 * Validate one pair's stored copies against the target connection
 * (TODO-sync-transaksi.md Phase 3, Usulan §6.3).
 *
 * Every copy nothing of which has reached the target (pulled, ready,
 * blocked, failed) is matched again: `ready` with the draft to send in the
 * target's ids, or `blocked` with every reason. Copies being sent or already
 * sent are not touched.
 *
 * Reads only, from both connections. An ESB failure stops the run; copies
 * validated before it keep their new result, the rest keep their old one.
 *
 * Filters: `refresh_mapping` (bool) forgets the pair's remembered matches
 * first.
 */
class ValidateSyncDocuments
{
    private const CHUNK = 100;

    /**
     * @var array{ready: int, blocked: int}
     */
    private array $counts;

    public function __construct(
        private readonly EsbAdapters $adapters,
        private readonly SyncDocumentTypes $types,
    ) {}

    public function handle(SyncRun $run): void
    {
        $this->counts = ['ready' => 0, 'blocked' => 0];

        $type = $this->types->for($run->document_type);

        try {
            $references = new ReferenceResolver(
                $this->adapters->for($run->source_connection),
                $this->adapters->for($run->target_connection),
            );

            if (($run->filters['refresh_mapping'] ?? false) === true) {
                $references->forgetRemembered();
            }

            $documents = SyncDocument::query()
                ->where('document_type', $run->document_type)
                ->where('source_connection', $run->source_connection)
                ->where('target_connection', $run->target_connection)
                ->whereIn('status', SyncDocumentStatus::validatable())
                ->lazyById(self::CHUNK);

            foreach ($documents as $document) {
                $resolution = $type->resolve($document->payload, $document->source_number, $references);

                $this->apply($run, $document, $resolution);
            }
        } catch (EsbConfigurationException $exception) {
            $run->stop('Validation stopped: '.$exception->getMessage(), $this->counts);

            return;
        } catch (EsbException $exception) {
            $run->stop('Validation stopped: '.$exception->safeMessage(), $this->counts);

            return;
        }

        $run->finish($this->counts);
    }

    /**
     * Store the result, unless the copy moved on while the target was being
     * read (pulled again, or picked up by a push).
     */
    private function apply(SyncRun $run, SyncDocument $read, SyncResolution $resolution): void
    {
        DB::transaction(function () use ($run, $read, $resolution): void {
            $document = SyncDocument::query()->lockForUpdate()->find($read->id);

            if ($document === null
                || ! in_array($document->status, SyncDocumentStatus::validatable(), true)
                || $document->payload_hash !== $read->payload_hash) {
                return;
            }

            $from = $document->status;
            $to = $resolution->status();
            $reasons = $resolution->isReady() ? null : $resolution->reasons;

            $changed = $from !== $to
                || $document->block_reasons !== $reasons
                || $document->resolved_payload !== $resolution->draft;

            $previousError = $document->last_error;

            $document->fill([
                'status' => $to,
                'resolved_payload' => $resolution->draft,
                'validated_hash' => $resolution->isReady() ? $document->payload_hash : null,
                'block_reasons' => $reasons,
                'last_error' => null,
                'validated_at' => now(),
            ])->save();

            if ($resolution->isReady()) {
                $this->counts['ready']++;
            } else {
                $this->counts['blocked']++;
            }

            if (! $changed) {
                return;
            }

            SyncDocumentEvent::query()->create([
                'sync_document_id' => $document->id,
                'event' => 'validated',
                'from_status' => $from->value,
                'to_status' => $to->value,
                'user_id' => $run->user_id,
                'sync_run_id' => $run->id,
                'context' => array_filter([
                    'reasons' => $reasons,
                    'previous_error' => $previousError,
                ], static fn (mixed $value): bool => $value !== null),
            ]);
        });
    }
}
