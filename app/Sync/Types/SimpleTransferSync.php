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
use Illuminate\Support\Str;

/**
 * Simple transfers (location to location), the sixth transaction the sync
 * carries (TODO-sync-transaksi.md Phase 5.1).
 *
 * One that moves assets, or names a cost center or a project, is blocked:
 * neither can be matched yet (ADR-019). Attachments are not synced.
 */
final class SimpleTransferSync implements SyncableDocument
{
    use ReadsInventoryPayload;

    private const KIND = InventoryKind::SimpleTransfers;

    private const HEADER_FIELDS = ['number', 'date', 'notes', 'costCenter', 'project'];

    private const LINE_FIELDS = ['productDetailId', 'productCode', 'unit', 'qty'];

    /** The vendor documents 1 New, 2 Rejected, 3 Authorized; only 3 counts (B4). */
    private const AUTHORIZED_STATUS_NAMES = ['AUTHORIZED'];

    public function type(): SyncDocumentType
    {
        return SyncDocumentType::SimpleTransfer;
    }

    /**
     * The list takes no branch. Its rows name the origin branch without its
     * id, so each row's branch is told by the source's own branch names, and
     * a pull for branches keeps only theirs.
     */
    public function listPage(EsbConnectionScope $source, SyncPullFilter $filter, int $page, int $limit): SyncListPage
    {
        $result = $source->make(InventoryDocumentSource::class)->listDocuments(self::KIND, new InventoryDocumentQuery(
            page: $page,
            limit: min($limit, InventoryDocumentQuery::MAX_LIMIT),
            dateFrom: $filter->dateFrom,
            dateTo: $filter->dateTo,
        ));

        $ids = $this->branchIdsByName($source);
        $items = [];

        foreach ($result->documents as $summary) {
            $branchName = $summary->from?->branchName;
            $branchId = $ids[ReferenceResolver::normalise($branchName)] ?? null;

            if ($filter->branchIds !== [] && ! in_array($branchId, $filter->branchIds, true)) {
                continue;
            }

            if (($item = $this->listItem($summary, $branchId, $branchName)) !== null) {
                $items[] = $item;
            }
        }

        return new SyncListPage(
            items: $items,
            total: $result->pagination !== null ? $result->pagination->count : count($items),
            hasMorePages: $result->pagination?->hasMorePages() ?? false,
        );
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

        // The stock check answered with the detail is not part of the copy.
        unset($payload['stockUsed']);

        $payload['branchId'] = $document->from?->branchId;
        $payload['branchName'] = $document->from?->branchName;

        return $payload;
    }

    public function fingerprint(array $payload): array
    {
        $header = array_intersect_key($payload, array_flip(self::HEADER_FIELDS));
        $from = $this->side($payload, 'from');
        $to = $this->side($payload, 'to');
        $carryOver = $this->side($payload, 'carryOver');

        $header['originBranchId'] = $from['branchId'] ?? null;
        $header['originLocationId'] = $from['locationId'] ?? null;
        $header['destinationBranchId'] = $to['branchId'] ?? null;
        $header['destinationLocationId'] = $to['locationId'] ?? null;
        $header['costCenterId'] = $carryOver['costCenterId'] ?? null;
        $header['projectId'] = $carryOver['projectId'] ?? null;
        $header['hasAssets'] = $carryOver['hasAssets'] ?? false;

        ksort($header);

        $header['lines'] = $this->fingerprintLines($payload, self::LINE_FIELDS, ['qty']);

        return $header;
    }

    /**
     * B1 "match by code" (TODO-sync-transaksi.md Phase 5.1): each branch by
     * its code, each location by its name on its matched branch, each line's
     * product by its code and unit. The ERP takes the same product on more
     * than one line, so that is not blocked. The notes carry
     * "[SYNC <source>: <number>]".
     */
    public function resolve(array $payload, string $sourceNumber, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $target = $references->targetName();
        $from = $this->side($payload, 'from');
        $to = $this->side($payload, 'to');
        $carryOver = $this->side($payload, 'carryOver');

        if (($carryOver['hasAssets'] ?? false) === true) {
            $reasons[] = 'It transfers assets: asset transfers are not synced.';
        }

        $costCenter = $this->text($payload, 'costCenter');

        if ($costCenter !== null || $this->id($carryOver, 'costCenterId') !== null) {
            $reasons[] = sprintf('Cost center "%s": matching cost centers in %s is not supported yet.', $costCenter ?? '#'.$this->id($carryOver, 'costCenterId'), $target);
        }

        $project = $this->text($payload, 'project');

        if ($project !== null || $this->id($carryOver, 'projectId') !== null) {
            $reasons[] = sprintf('Project "%s": matching projects in %s is not supported yet.', $project ?? '#'.$this->id($carryOver, 'projectId'), $target);
        }

        $date = $this->date($payload, 'date');

        if ($date === null) {
            $reasons[] = 'The document has no date.';
        }

        $notes = $this->markedNotes($payload, $sourceNumber, $references, SaveInventoryDocumentRequest::NOTES_MAX, $reasons);

        $origin = $this->location($from, 'origin', $references, $reasons);
        $destination = $this->location($to, 'destination', $references, $reasons);

        $lines = $this->lines($payload);

        if ($lines === []) {
            $reasons[] = 'The document has no lines.';
        } elseif (count($lines) > SaveInventoryDocumentRequest::MAX_LINES) {
            $reasons[] = sprintf('It has more than %d lines.', SaveInventoryDocumentRequest::MAX_LINES);
        }

        $draftLines = [];

        foreach ($lines as $index => $line) {
            $prefix = sprintf('Line %d: ', $index + 1);
            $qty = $this->number($line, 'qty');
            $lineReasons = [];

            if ($qty === null || $qty <= 0) {
                $lineReasons[] = $prefix.'the quantity must be more than zero.';
            }

            $product = $this->lineProduct($line, $prefix, $this->id($from, 'branchId'), $references, $lineReasons);

            array_push($reasons, ...$lineReasons);

            if ($lineReasons === [] && $product !== null && $qty !== null) {
                $draftLines[] = new InventoryDraftLine(productDetailId: $product->targetId, qty: $this->whole($qty));
            }
        }

        $reasons = array_values(array_unique($reasons));

        if ($reasons !== [] || $date === null || $origin === null || $destination === null) {
            return SyncResolution::blocked($reasons);
        }

        /** @var array<string, mixed> $draft */
        $draft = json_decode((string) json_encode(new InventoryDraft(
            date: $date,
            branchId: null,
            locationId: $origin->targetId,
            destinationBranchId: null,
            destinationLocationId: $destination->targetId,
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
            branchId: null,
            locationId: $this->id($draft, 'locationId'),
            destinationBranchId: null,
            destinationLocationId: $this->id($draft, 'destinationLocationId'),
            notes: $this->text($draft, 'notes'),
            lines: array_map(fn (array $line): InventoryDraftLine => new InventoryDraftLine(
                productDetailId: (int) ($line['productDetailId'] ?? 0),
                qty: $this->whole($this->number($line, 'qty') ?? 0.0),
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

    /**
     * One side's target location: its branch by code, then the location by
     * name on that branch.
     *
     * @param  array<string, mixed>  $side
     * @param  list<string>  $reasons
     */
    private function location(array $side, string $which, ReferenceResolver $references, array &$reasons): ?ResolvedReference
    {
        $sourceLocationId = $this->id($side, 'locationId');

        if ($sourceLocationId === null) {
            $reasons[] = sprintf('The document has no %s location.', $which);

            return null;
        }

        $branch = $this->reference(
            $this->id($side, 'branchId'),
            sprintf('The document has no %s branch.', $which),
            fn (int $id): ResolvedReference => $references->branch($id, $this->text($side, 'branchName')),
            $reasons,
        );

        if ($branch === null) {
            return null;
        }

        return $this->reference(
            $sourceLocationId,
            '',
            fn (int $id): ResolvedReference => $references->location($id, $this->text($side, 'locationName'), $branch),
            $reasons,
        );
    }
}
