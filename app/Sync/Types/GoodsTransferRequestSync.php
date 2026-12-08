<?php

namespace App\Sync\Types;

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
use App\Sync\SyncableDocument;
use App\Sync\SyncDocumentType;
use App\Sync\SyncListPage;
use App\Sync\SyncPullFilter;
use App\Sync\SyncResolution;
use App\Sync\Types\Concerns\ReadsInventoryPayload;
use App\Sync\UnresolvedReference;
use Illuminate\Support\Str;

/**
 * Goods transfer requests, the fourth transaction the sync carries
 * (TODO-sync-transaksi.md Phase 5.1).
 *
 * Inventory requests only: one that moves assets is blocked, as the
 * gateway's own form does not make those either ([ESB-035]). Attachments
 * are not synced, nor the deliveries made against a request: those are
 * documents of their own (Phase 5.2).
 */
final class GoodsTransferRequestSync implements SyncableDocument
{
    use ReadsInventoryPayload;

    private const KIND = InventoryKind::GoodsTransferRequests;

    /**
     * Fields a create would carry, and the cost center and project, which
     * block a send while they cannot be matched. Names, stock figures,
     * editors and the status are the source's own.
     */
    private const HEADER_FIELDS = ['number', 'date', 'notes', 'costCenter', 'project'];

    private const LINE_FIELDS = ['productCode', 'unit', 'qty', 'requestedQty'];

    /**
     * Source status names that mean "authorized" (B4). The vendor documents
     * the transfer request statuses (InventoryKind::statuses()): 3
     * Authorized, then 6 Delivering and 8 Finished, which a request reaches
     * only once authorized.
     */
    private const AUTHORIZED_STATUS_NAMES = ['AUTHORIZED', 'DELIVERING', 'FINISHED'];

    public function type(): SyncDocumentType
    {
        return SyncDocumentType::GoodsTransferRequest;
    }

    /**
     * The list takes one origin branch. A pull for one branch asks for it;
     * a pull for several reads every branch and keeps theirs. The list names
     * the origin branch but gives no id, so it is told apart by the source's
     * own branch names (the same database, so the same names).
     */
    public function listPage(EsbConnectionScope $source, SyncPullFilter $filter, int $page, int $limit): SyncListPage
    {
        $single = count($filter->branchIds) === 1 ? $filter->branchIds[0] : null;

        $result = $source->make(InventoryDocumentSource::class)->listDocuments(self::KIND, new InventoryDocumentQuery(
            page: $page,
            limit: min($limit, InventoryDocumentQuery::MAX_LIMIT),
            dateFrom: $filter->dateFrom,
            dateTo: $filter->dateTo,
            branchId: $single,
        ));

        // Upper-cased name => id, of the branches the pull asked for.
        $wanted = count($filter->branchIds) > 1 ? $this->branchIdsByName($source, $filter->branchIds) : [];

        $items = [];

        foreach ($result->documents as $summary) {
            $branchName = $summary->from?->branchName;
            $branchId = $single;

            if (count($filter->branchIds) > 1) {
                $branchId = $wanted[ReferenceResolver::normalise($branchName)] ?? null;

                if ($branchId === null) {
                    continue;
                }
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
            // Listed a moment ago, answered with none: as good as not found.
            throw new EsbNotFoundException(new EsbContext(
                correlationId: (string) Str::uuid(),
                operation: self::KIND->value.'.view',
                family: EsbFamily::Core,
                connection: $source->name(),
            ));
        }

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode($document), true);

        // The pull's own columns read the branch from the top of the payload.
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
        $header['purchaseRequestNumbers'] = $carryOver['purchaseRequestNumbers'] ?? [];
        $header['hasAssets'] = $carryOver['hasAssets'] ?? false;

        ksort($header);

        $header['lines'] = $this->fingerprintLines($payload, self::LINE_FIELDS, ['qty', 'requestedQty']);

        return $header;
    }

    /**
     * B1 "match by code" (TODO-sync-transaksi.md Phase 5.1):
     *
     * - the origin and destination branches by their code;
     * - the origin location, when there is one, by its name among the
     *   target origin branch's locations;
     * - each line's product by its code and unit;
     * - the purchase requests it was raised from by the target numbers this
     *   sync gave them: one not sent yet blocks the request.
     *
     * An asset request, a cost center or a project blocks the document. B3
     * "every status": the source status is not checked.
     *
     * The notes carry "[SYNC <source>: <number>]".
     */
    public function resolve(array $payload, string $sourceNumber, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $target = $references->targetName();
        $from = $this->side($payload, 'from');
        $to = $this->side($payload, 'to');
        $carryOver = $this->side($payload, 'carryOver');

        if (($carryOver['hasAssets'] ?? false) === true) {
            $reasons[] = 'It transfers assets: asset transfer requests are not synced.';
        }

        if (($costCenter = $this->text($payload, 'costCenter')) !== null) {
            $reasons[] = sprintf('Cost center "%s": matching cost centers in %s is not supported yet.', $costCenter, $target);
        }

        if (($project = $this->text($payload, 'project')) !== null) {
            $reasons[] = sprintf('Project "%s": matching projects in %s is not supported yet.', $project, $target);
        }

        $date = $this->date($payload, 'date');

        if ($date === null) {
            $reasons[] = 'The document has no date.';
        }

        $notes = $this->markedNotes($payload, $sourceNumber, $references, SaveInventoryDocumentRequest::NOTES_MAX, $reasons);

        $origin = $this->reference(
            $this->id($from, 'branchId'),
            'The document has no origin branch.',
            fn (int $id): ResolvedReference => $references->branch($id, $this->text($from, 'branchName')),
            $reasons,
        );

        $destination = $this->reference(
            $this->id($to, 'branchId'),
            'The document has no destination branch.',
            fn (int $id): ResolvedReference => $references->branch($id, $this->text($to, 'branchName')),
            $reasons,
        );

        $location = null;
        $sourceLocationId = $this->id($from, 'locationId');

        if ($sourceLocationId !== null && $origin !== null) {
            $location = $this->reference(
                $sourceLocationId,
                '',
                fn (int $id): ResolvedReference => $references->location($id, $this->text($from, 'locationName'), $origin),
                $reasons,
            );
        }

        $purchaseRequests = [];

        foreach (is_array($carryOver['purchaseRequestNumbers'] ?? null) ? $carryOver['purchaseRequestNumbers'] : [] as $number) {
            if (! is_string($number) || trim($number) === '') {
                continue;
            }

            try {
                $purchaseRequests[] = $references->sentDocument(SyncDocumentType::PurchaseRequest, trim($number));
            } catch (UnresolvedReference $unresolved) {
                $reasons[] = $unresolved->getMessage();
            }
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
            $qty = is_numeric($line['qty'] ?? null) ? (float) $line['qty'] : null;
            $requested = is_numeric($line['requestedQty'] ?? null) ? (float) $line['requestedQty'] : null;
            $lineReasons = [];

            if ($qty === null || $qty <= 0) {
                $lineReasons[] = $prefix.'the quantity must be more than zero.';
            }

            if ($requested !== null && $requested < 0) {
                $lineReasons[] = $prefix.'the requested quantity cannot be negative.';
            }

            $product = $this->lineProduct($line, $prefix, $this->id($from, 'branchId'), $references, $lineReasons);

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
                    requestQty: $requested === null ? null : $this->whole($requested),
                );
            }
        }

        $reasons = array_values(array_unique($reasons));

        if ($reasons !== [] || $date === null || $origin === null || $destination === null) {
            return SyncResolution::blocked($reasons);
        }

        $draft = new InventoryDraft(
            date: $date,
            branchId: $origin->targetId,
            locationId: $location?->targetId,
            destinationBranchId: $destination->targetId,
            destinationLocationId: null,
            notes: $notes,
            lines: $draftLines,
        );

        /** @var array<string, mixed> $array */
        $array = json_decode((string) json_encode($draft), true);

        return SyncResolution::ready([...$array, 'purchaseRequestNumbers' => $purchaseRequests]);
    }

    public function create(EsbConnectionScope $target, array $draft): ?string
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = is_array($draft['lines'] ?? null) ? array_values(array_filter($draft['lines'], 'is_array')) : [];

        /** @var list<string> $purchaseRequests */
        $purchaseRequests = array_values(array_filter(
            is_array($draft['purchaseRequestNumbers'] ?? null) ? $draft['purchaseRequestNumbers'] : [],
            'is_string',
        ));

        return $target->make(InventoryDocumentSource::class)->createDocument(
            self::KIND,
            new InventoryDraft(
                date: (string) ($draft['date'] ?? ''),
                branchId: $this->id($draft, 'branchId'),
                locationId: $this->id($draft, 'locationId'),
                destinationBranchId: $this->id($draft, 'destinationBranchId'),
                destinationLocationId: null,
                notes: $this->text($draft, 'notes'),
                lines: array_map(fn (array $line): InventoryDraftLine => new InventoryDraftLine(
                    productDetailId: (int) ($line['productDetailId'] ?? 0),
                    qty: $this->whole(is_numeric($line['qty'] ?? null) ? (float) $line['qty'] : 0.0),
                    requestQty: is_numeric($line['requestQty'] ?? null) ? $this->whole((float) $line['requestQty']) : null,
                ), $lines),
            ),
            new InventoryCarryOver(purchaseRequestNumbers: $purchaseRequests),
        );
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
