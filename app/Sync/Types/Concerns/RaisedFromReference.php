<?php

namespace App\Sync\Types\Concerns;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\InventoryCarryOver;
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
use App\Sync\SyncListPage;
use App\Sync\SyncPullFilter;
use App\Sync\SyncResolution;
use App\Sync\UnresolvedReference;
use Illuminate\Support\Str;

/**
 * Goods deliveries and goods receipts: inventory documents the ERP creates
 * from a reference document, POST .../{refNum} (TODO-sync-transaksi.md
 * Phase 5.2, Usulan §6.8).
 *
 * On the target the reference is the document this sync sent there, so a
 * document waits until its reference is sent, and then points at the
 * target's number. B1 "match by code": the branch the document is kept at by
 * its code, its location by name, each product by its code and unit. Assets,
 * deliveries to several addresses, expiry batches, cost centers and projects
 * are not carried yet. Attachments are not synced.
 */
trait RaisedFromReference
{
    use ReadsInventoryPayload;

    /** Line notes the vendor takes (create: "Max 200 chars"). */
    private const LINE_NOTES_MAX = 200;

    private const HEADER_FIELDS = ['number', 'date', 'notes', 'reference', 'transactionType'];

    private const LINE_FIELDS = ['productDetailId', 'productCode', 'unit', 'qty', 'notes'];

    abstract private function kind(): InventoryKind;

    /** Which side of the document names its branch and location: from or to. */
    abstract private function branchSide(): string;

    /**
     * The target's number of the document's reference.
     *
     * @throws UnresolvedReference
     */
    abstract private function targetReference(?string $transactionType, string $reference, ReferenceResolver $references): string;

    /** Why a line's quantity cannot be sent, or null. */
    abstract private function quantityProblem(float $qty): ?string;

    abstract private function assetsReason(): string;

    /** Whether a line sends the target product as well as its product detail. */
    abstract private function sendsProduct(): bool;

    /** @return list<string> source status names that mean "authorized" (B4) */
    abstract private function authorizedStatusNames(): array;

    /**
     * The list takes one branch and names it on every row, so a pull for
     * several branches asks for each in turn. "Pending" rows (a reference not
     * yet delivered or received) have no number and are left out.
     */
    public function listPage(EsbConnectionScope $source, SyncPullFilter $filter, int $page, int $limit): SyncListPage
    {
        $branches = $filter->branchIds === [] ? [null] : $filter->branchIds;
        $items = [];
        $total = 0;
        $more = false;

        foreach ($branches as $branchId) {
            $result = $source->make(InventoryDocumentSource::class)->listDocuments($this->kind(), new InventoryDocumentQuery(
                page: $page,
                limit: min($limit, InventoryDocumentQuery::MAX_LIMIT),
                dateFrom: $filter->dateFrom,
                dateTo: $filter->dateTo,
                branchId: $branchId,
            ));

            foreach ($result->documents as $summary) {
                $side = $this->branchSide() === 'from' ? $summary->from : $summary->to;
                $item = $this->listItem($summary, $side->branchId ?? $branchId, $side?->branchName);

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
        $document = $source->make(InventoryDocumentSource::class)->findDocument($this->kind(), $number);

        if ($document === null) {
            throw new EsbNotFoundException(new EsbContext(
                correlationId: (string) Str::uuid(),
                operation: $this->kind()->value.'.view',
                family: EsbFamily::Core,
                connection: $source->name(),
            ));
        }

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode($document), true);

        // The stock check is the source's running figure, not the document.
        unset($payload['stockUsed']);

        $side = $this->branchSide() === 'from' ? $document->from : $document->to;
        $payload['branchId'] = $side?->branchId;
        $payload['branchName'] = $side?->branchName;

        return $payload;
    }

    public function fingerprint(array $payload): array
    {
        $header = array_intersect_key($payload, array_flip(self::HEADER_FIELDS));
        $side = $this->side($payload, $this->branchSide());
        $carryOver = $this->side($payload, 'carryOver');

        $header['branchId'] = $side['branchId'] ?? null;
        $header['locationId'] = $side['locationId'] ?? null;

        foreach (['costCenterId', 'projectId', 'hasAssets', 'hasMultiAddress', 'hasExpiries'] as $field) {
            $header[$field] = $carryOver[$field] ?? null;
        }

        ksort($header);

        $header['lines'] = $this->fingerprintLines($payload, self::LINE_FIELDS, ['qty']);

        return $header;
    }

    public function resolve(array $payload, string $sourceNumber, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $target = $references->targetName();
        $side = $this->side($payload, $this->branchSide());
        $carryOver = $this->side($payload, 'carryOver');

        if (($carryOver['hasAssets'] ?? false) === true) {
            $reasons[] = $this->assetsReason();
        }

        if (($carryOver['hasMultiAddress'] ?? false) === true) {
            $reasons[] = 'Deliveries to several addresses are not synced yet.';
        }

        if (($carryOver['hasExpiries'] ?? false) === true) {
            $reasons[] = 'Expiry batches are not synced yet.';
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

        $reference = $this->text($carryOver, 'referenceNumber') ?? $this->text($payload, 'reference');
        $targetReference = null;

        if ($reference === null) {
            $reasons[] = 'The document has no reference.';
        } else {
            try {
                $targetReference = $this->targetReference($this->text($payload, 'transactionType'), $reference, $references);
            } catch (UnresolvedReference $unresolved) {
                $reasons[] = $unresolved->getMessage();
            }
        }

        $sourceBranchId = $this->id($side, 'branchId');

        $branch = $this->reference(
            $sourceBranchId,
            'The document has no branch.',
            fn (int $id): ResolvedReference => $references->branch($id, $this->text($side, 'branchName')),
            $reasons,
        );

        $location = null;
        $sourceLocationId = $this->id($side, 'locationId');

        if ($sourceLocationId === null) {
            $reasons[] = 'The document has no location.';
        } elseif ($branch !== null) {
            $location = $this->reference(
                $sourceLocationId,
                '',
                fn (int $id): ResolvedReference => $references->location($id, $this->text($side, 'locationName'), $branch),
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
            $lineNotes = $this->text($line, 'notes');
            $lineReasons = [];

            if ($qty === null) {
                $lineReasons[] = $prefix.'it has no quantity.';
            } elseif (($problem = $this->quantityProblem($qty)) !== null) {
                $lineReasons[] = $prefix.$problem;
            }

            if ($lineNotes !== null && mb_strlen($lineNotes) > self::LINE_NOTES_MAX) {
                $lineReasons[] = $prefix.sprintf('its notes are longer than %d characters.', self::LINE_NOTES_MAX);
            }

            $product = $this->lineProduct($line, $prefix, $sourceBranchId, $references, $lineReasons);
            $productId = null;

            if ($product !== null) {
                if (isset($seen[$product->targetId])) {
                    $lineReasons[] = $prefix.sprintf('product %s is already on line %d.', $this->productLabel($line, $product), $seen[$product->targetId]);
                } else {
                    $seen[$product->targetId] = $number;
                }

                if ($this->sendsProduct()) {
                    try {
                        $productId = $references->targetProductOf($this->productCodeOf($line, $product), $product->targetId);
                    } catch (UnresolvedReference $unresolved) {
                        $lineReasons[] = $prefix.$unresolved->getMessage();
                    }
                }
            }

            array_push($reasons, ...$lineReasons);

            if ($lineReasons === [] && $product !== null && $qty !== null) {
                $draftLines[] = new InventoryDraftLine(
                    productDetailId: $product->targetId,
                    qty: $this->whole($qty),
                    notes: $lineNotes,
                    productId: $productId,
                );
            }
        }

        $reasons = array_values(array_unique($reasons));

        if ($reasons !== [] || $date === null || $branch === null || $location === null || $targetReference === null) {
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

        return SyncResolution::ready([...$draft, 'referenceNumber' => $targetReference]);
    }

    public function create(EsbConnectionScope $target, array $draft): ?string
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = is_array($draft['lines'] ?? null) ? array_values(array_filter($draft['lines'], 'is_array')) : [];

        return $target->make(InventoryDocumentSource::class)->createDocument(
            $this->kind(),
            new InventoryDraft(
                date: (string) ($draft['date'] ?? ''),
                branchId: $this->id($draft, 'branchId'),
                locationId: $this->id($draft, 'locationId'),
                destinationBranchId: null,
                destinationLocationId: null,
                notes: $this->text($draft, 'notes'),
                lines: array_map(fn (array $line): InventoryDraftLine => new InventoryDraftLine(
                    productDetailId: (int) ($line['productDetailId'] ?? 0),
                    qty: $this->whole($this->number($line, 'qty') ?? 0.0),
                    notes: $this->text($line, 'notes'),
                    productId: $this->id($line, 'productId'),
                ), $lines),
            ),
            new InventoryCarryOver(referenceNumber: $this->text($draft, 'referenceNumber')),
        );
    }

    public function authorize(EsbConnectionScope $target, string $number): void
    {
        $target->make(InventoryDocumentSource::class)->decideDocument($this->kind(), $number, ApprovalDecision::Authorize);
    }

    public function isAuthorizedAtSource(SyncDocument $document): bool
    {
        return in_array(ReferenceResolver::normalise($document->source_status_name), $this->authorizedStatusNames(), true);
    }

    /**
     * The product code a matched line was matched on: the line's own, or the
     * one read from the source ("<code> <unit>").
     *
     * @param  array<string, mixed>  $line
     */
    private function productCodeOf(array $line, ResolvedReference $product): string
    {
        $unit = (string) $this->text($line, 'unit');

        return $this->text($line, 'productCode')
            ?? mb_substr($product->matchedOn, 0, max(0, mb_strlen($product->matchedOn) - mb_strlen($unit) - 1));
    }
}
