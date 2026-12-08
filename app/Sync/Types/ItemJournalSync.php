<?php

namespace App\Sync\Types;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\InventoryDocumentQuery;
use App\Domain\Canonical\InventoryDraft;
use App\Domain\Canonical\InventoryDraftLine;
use App\Domain\Canonical\InventoryKind;
use App\Http\Requests\Inventory\SaveInventoryDocumentRequest;
use App\Integrations\Contracts\InventoryDocumentSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\EsbContext;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbNotFoundException;
use App\Models\SyncDocument;
use App\Sync\ReferenceResolver;
use App\Sync\ResolvedReference;
use App\Sync\SyncableDocument;
use App\Sync\SyncDocumentType;
use App\Sync\SyncListPage;
use App\Sync\SyncPullFilter;
use App\Sync\SyncResolution;
use App\Sync\Types\Concerns\ReadsInventoryPayload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Item journals (stock adjustments), the fifth transaction the sync carries
 * (TODO-sync-transaksi.md Phase 5.1).
 *
 * The request template a journal was filled from is not carried: it only
 * records where the lines came from, and the ERP's templates for journals
 * are not known to be the purchase request templates the sync matches.
 * Attachments are not synced.
 */
final class ItemJournalSync implements SyncableDocument
{
    use ReadsInventoryPayload;

    private const KIND = InventoryKind::ItemJournals;

    private const HEADER_FIELDS = ['number', 'date', 'notes'];

    private const LINE_FIELDS = ['productDetailId', 'productCode', 'unit', 'qty', 'cost', 'purposeId'];

    /**
     * Source status names that mean "authorized" (B4): 3 Authorized, and 38
     * Waiting For Approval and 53 Approved, which a journal reaches only once
     * authorized (InventoryKind::statuses()).
     */
    private const AUTHORIZED_STATUS_NAMES = ['AUTHORIZED', 'WAITING FOR APPROVAL', 'APPROVED'];

    public function type(): SyncDocumentType
    {
        return SyncDocumentType::ItemJournal;
    }

    /**
     * The list takes one branch and names it on every row, so a pull for
     * several branches asks for each in turn: the page counts are those of
     * the branches together.
     */
    public function listPage(EsbConnectionScope $source, SyncPullFilter $filter, int $page, int $limit): SyncListPage
    {
        $branches = $filter->branchIds === [] ? [null] : $filter->branchIds;
        $items = [];
        $total = 0;
        $more = false;

        foreach ($branches as $branchId) {
            $result = $source->make(InventoryDocumentSource::class)->listDocuments(self::KIND, new InventoryDocumentQuery(
                page: $page,
                limit: min($limit, InventoryDocumentQuery::MAX_LIMIT),
                dateFrom: $filter->dateFrom,
                dateTo: $filter->dateTo,
                branchId: $branchId,
            ));

            foreach ($result->documents as $summary) {
                $item = $this->listItem($summary, $summary->from->branchId ?? $branchId, $summary->from?->branchName);

                if ($item !== null) {
                    $items[] = $item;
                }
            }

            $total += $result->pagination !== null ? $result->pagination->count : count($result->documents);
            $more = $more || ($result->pagination?->hasMorePages() ?? false);
        }

        return new SyncListPage(items: $items, total: $total, hasMorePages: $more);
    }

    public function fetch(EsbConnectionScope $source, string $number): array
    {
        $document = $source->make(InventoryDocumentSource::class)->findDocument(self::KIND, $number);

        if ($document === null) {
            throw new EsbNotFoundException(new EsbContext(
                correlationId: (string) Str::uuid(),
                operation: self::KIND->value.'.view',
                family: EsbFamily::Core,
                connection: $source->name(),
            ));
        }

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode($document), true);

        $payload['branchId'] = $document->from?->branchId;
        $payload['branchName'] = $document->from?->branchName;

        return $payload;
    }

    public function fingerprint(array $payload): array
    {
        $header = array_intersect_key($payload, array_flip(self::HEADER_FIELDS));
        $from = $this->side($payload, 'from');

        $header['branchId'] = $from['branchId'] ?? null;
        $header['locationId'] = $from['locationId'] ?? null;

        ksort($header);

        $header['lines'] = $this->fingerprintLines($payload, self::LINE_FIELDS, ['qty', 'cost']);

        return $header;
    }

    /**
     * B1 "match by code" (TODO-sync-transaksi.md Phase 5.1): the branch by
     * its code, the location by its name on the matched branch, each line's
     * product by its code and unit, and its purpose by name. A quantity may
     * be negative (stock taken out), as on the gateway's own form. The notes
     * carry "[SYNC <source>: <number>]".
     */
    public function resolve(array $payload, string $sourceNumber, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $from = $this->side($payload, 'from');

        $date = $this->date($payload, 'date');

        if ($date === null) {
            $reasons[] = 'The document has no date.';
        } elseif ($date > Carbon::now('Asia/Jakarta')->toDateString()) {
            $reasons[] = 'The date is in the future.';
        }

        $notes = $this->markedNotes($payload, $sourceNumber, $references, SaveInventoryDocumentRequest::NOTES_MAX, $reasons);

        $sourceBranchId = $this->id($from, 'branchId');

        $branch = $this->reference(
            $sourceBranchId,
            'The document has no branch.',
            fn (int $id): ResolvedReference => $references->branch($id, $this->text($from, 'branchName')),
            $reasons,
        );

        $location = null;
        $sourceLocationId = $this->id($from, 'locationId');

        if ($sourceLocationId === null) {
            $reasons[] = 'The document has no location.';
        } elseif ($branch !== null) {
            $location = $this->reference(
                $sourceLocationId,
                '',
                fn (int $id): ResolvedReference => $references->location($id, $this->text($from, 'locationName'), $branch),
                $reasons,
            );
        }

        $lines = $this->lines($payload);

        if ($lines === []) {
            $reasons[] = 'The document has no lines.';
        } elseif (count($lines) > SaveInventoryDocumentRequest::MAX_LINES) {
            $reasons[] = sprintf('It has more than %d lines.', SaveInventoryDocumentRequest::MAX_LINES);
        }

        $draftLines = [];

        /** @var array<int, int> $seen target product detail id => line number */
        $seen = [];

        foreach ($lines as $index => $line) {
            $number = $index + 1;
            $prefix = sprintf('Line %d: ', $number);
            $qty = $this->number($line, 'qty');
            $cost = $this->number($line, 'cost');
            $lineReasons = [];

            if ($qty === null) {
                $lineReasons[] = $prefix.'it has no quantity.';
            }

            if ($cost !== null && $cost < 0) {
                $lineReasons[] = $prefix.'the cost cannot be negative.';
            }

            // A line without a purpose is sent without one, as the form allows.
            $purposeReasons = [];
            $purpose = $this->reference(
                $this->id($line, 'purposeId'),
                '',
                fn (int $id): ResolvedReference => $references->purpose($id, $this->text($line, 'purpose')),
                $purposeReasons,
            );

            foreach ($purposeReasons as $reason) {
                $lineReasons[] = $prefix.$reason;
            }

            $product = $this->lineProduct($line, $prefix, $sourceBranchId, $references, $lineReasons);

            if ($product !== null) {
                if (isset($seen[$product->targetId])) {
                    $lineReasons[] = $prefix.sprintf('product %s is already on line %d.', $this->productLabel($line, $product), $seen[$product->targetId]);
                } else {
                    $seen[$product->targetId] = $number;
                }
            }

            array_push($reasons, ...$lineReasons);

            if ($lineReasons === [] && $product !== null && $qty !== null) {
                $draftLines[] = new InventoryDraftLine(
                    productDetailId: $product->targetId,
                    qty: $this->whole($qty),
                    purposeId: $purpose?->targetId,
                    cost: $cost === null ? null : $this->whole($cost),
                );
            }
        }

        $reasons = array_values(array_unique($reasons));

        if ($reasons !== [] || $date === null || $branch === null || $location === null) {
            return SyncResolution::blocked($reasons);
        }

        /** @var array<string, mixed> $draft */
        $draft = json_decode((string) json_encode(new InventoryDraft(
            date: $date,
            branchId: $branch->targetId,
            locationId: $location->targetId,
            destinationBranchId: null,
            destinationLocationId: null,
            notes: $notes,
            lines: $draftLines,
        )), true);

        return SyncResolution::ready($draft);
    }

    public function create(EsbConnectionScope $target, array $draft): ?string
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = is_array($draft['lines'] ?? null) ? array_values(array_filter($draft['lines'], 'is_array')) : [];

        return $target->make(InventoryDocumentSource::class)->createDocument(self::KIND, new InventoryDraft(
            date: (string) ($draft['date'] ?? ''),
            branchId: $this->id($draft, 'branchId'),
            locationId: $this->id($draft, 'locationId'),
            destinationBranchId: null,
            destinationLocationId: null,
            notes: $this->text($draft, 'notes'),
            lines: array_map(fn (array $line): InventoryDraftLine => new InventoryDraftLine(
                productDetailId: (int) ($line['productDetailId'] ?? 0),
                qty: $this->whole($this->number($line, 'qty') ?? 0.0),
                purposeId: $this->id($line, 'purposeId'),
                cost: ($cost = $this->number($line, 'cost')) === null ? null : $this->whole($cost),
            ), $lines),
        ));
    }

    public function authorize(EsbConnectionScope $target, string $number): void
    {
        $target->make(InventoryDocumentSource::class)->decideDocument(self::KIND, $number, ApprovalDecision::Authorize);
    }

    public function isAuthorizedAtSource(SyncDocument $document): bool
    {
        return in_array(ReferenceResolver::normalise($document->source_status_name), self::AUTHORIZED_STATUS_NAMES, true);
    }
}
