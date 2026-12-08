<?php

namespace App\Sync\Types;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\PurchaseOrderDraft;
use App\Domain\Canonical\PurchaseOrderDraftLine;
use App\Domain\Canonical\PurchaseOrderQuery;
use App\Domain\Canonical\PurchaseOrderSummary;
use App\Integrations\Contracts\PurchaseOrderSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Models\SyncDocument;
use App\Sync\ReferenceResolver;
use App\Sync\ResolvedReference;
use App\Sync\SyncableDocument;
use App\Sync\SyncDocumentType;
use App\Sync\SyncListItem;
use App\Sync\SyncListPage;
use App\Sync\SyncPullFilter;
use App\Sync\SyncResolution;
use App\Sync\UnresolvedReference;

/**
 * Purchase orders (TODO-sync-transaksi.md Phase 5.3).
 *
 * B1 "match by code": the branch by its code, the supplier by its code, the
 * currency by its sign, each line's product by its code and unit. An order
 * raised from purchase requests points at the target numbers of those
 * requests, so they are sent first (Usulan §6.8). Prices, discounts, VAT and
 * the tax base are copied as the source has them; the target's pricelist is
 * not consulted. The supplier's contact person is not carried; a cost
 * center, project or supplier branch blocks the order. Attachments are not
 * synced.
 */
final class PurchaseOrderSync implements SyncableDocument
{
    private const HEADER_FIELDS = [
        'number', 'date', 'requiredDate', 'branchId', 'supplierId', 'currencyId', 'rate',
        'dueDays', 'notes', 'footNote', 'purchaseRequestNumbers', 'costCenterId', 'projectId',
        'supplierBranchId', 'importDocument',
    ];

    private const LINE_FIELDS = [
        'productDetailId', 'productCode', 'uomName', 'qty', 'price', 'discount',
        'discountPercent', 'vat', 'vatValue', 'dppValue', 'notes',
    ];

    private const NUMBER_FIELDS = ['qty', 'price', 'discount', 'discountPercent', 'vat', 'vatValue', 'dppValue'];

    /** The vendor's caps on a create: additional info, line notes. */
    private const NOTES_MAX = 1000;

    private const LINE_NOTES_MAX = 100;

    /**
     * Source status names that mean "authorized" (B4). The vendor documents
     * 1 New, 2 Rejected and 3 Authorized; an order is finished or closed only
     * once authorized. Any other name leaves the target's copy a draft (TBD:
     * the names of a partly received order).
     */
    private const AUTHORIZED_STATUS_NAMES = ['AUTHORIZED', 'FINISHED', 'CLOSED'];

    public function type(): SyncDocumentType
    {
        return SyncDocumentType::PurchaseOrder;
    }

    public function listPage(EsbConnectionScope $source, SyncPullFilter $filter, int $page, int $limit): SyncListPage
    {
        $result = $source->make(PurchaseOrderSource::class)->listPurchaseOrders(new PurchaseOrderQuery(
            page: $page,
            limit: $limit,
            dateFrom: $filter->dateFrom,
            dateTo: $filter->dateTo,
            branchIds: $filter->branchIds,
        ));

        $items = array_map(
            static fn (PurchaseOrderSummary $summary): SyncListItem => new SyncListItem(
                number: $summary->number,
                date: $summary->date,
                branchId: $summary->branchId,
                branchName: $summary->branchName,
                statusId: $summary->statusId,
                statusName: $summary->statusName,
            ),
            array_values(array_filter($result->purchaseOrders, static fn (PurchaseOrderSummary $summary): bool => trim($summary->number) !== '')),
        );

        return new SyncListPage(
            items: $items,
            total: $result->pagination !== null ? $result->pagination->count : count($items),
            hasMorePages: $result->pagination?->hasMorePages() ?? false,
        );
    }

    public function fetch(EsbConnectionScope $source, string $number): array
    {
        $order = $source->make(PurchaseOrderSource::class)->findPurchaseOrder($number);

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode($order), true);

        return $payload;
    }

    public function fingerprint(array $payload): array
    {
        $header = array_intersect_key($payload, array_flip(self::HEADER_FIELDS));

        if (is_numeric($header['rate'] ?? null)) {
            $header['rate'] = (float) $header['rate'];
        }

        ksort($header);

        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];

        $header['lines'] = array_values(array_map(static function (mixed $line): array {
            $fields = is_array($line) ? array_intersect_key($line, array_flip(self::LINE_FIELDS)) : [];

            // 200 and 200.0 are the same quantity.
            foreach (self::NUMBER_FIELDS as $field) {
                if (is_numeric($fields[$field] ?? null)) {
                    $fields[$field] = (float) $fields[$field];
                }
            }

            ksort($fields);

            return $fields;
        }, $lines));

        return $header;
    }

    public function resolve(array $payload, string $sourceNumber, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $target = $references->targetName();

        foreach ([
            ['costCenterId', 'costCenterName', 'Cost center "%s": matching cost centers in %s is not supported yet.'],
            ['projectId', 'projectName', 'Project "%s": matching projects in %s is not supported yet.'],
            ['supplierBranchId', 'supplierBranchName', 'Supplier branch "%s": matching supplier branches in %s is not supported yet.'],
        ] as [$idField, $nameField, $message]) {
            $name = $this->text($payload, $nameField);

            if ($name !== null || $this->id($payload, $idField) !== null) {
                $reasons[] = sprintf($message, $name ?? '#'.$this->id($payload, $idField), $target);
            }
        }

        $date = $this->date($payload, 'date');
        $requiredDate = $this->date($payload, 'requiredDate');

        if ($date === null) {
            $reasons[] = 'The document has no date.';
        }

        if ($requiredDate === null) {
            $reasons[] = 'The document has no required date.';
        }

        $rate = $this->number($payload, 'rate');

        if ($rate === null || $rate <= 0) {
            $reasons[] = 'The rate must be more than zero.';
        }

        $marker = sprintf('[SYNC %s: %s]', $references->sourceName(), $sourceNumber);
        $notes = $this->text($payload, 'notes');
        $notes = $notes === null ? $marker : $notes.' '.$marker;

        if (mb_strlen($notes) > self::NOTES_MAX) {
            $reasons[] = sprintf('The notes are too long to add the sync marker (at most %d characters).', self::NOTES_MAX);
        }

        $branch = $this->reference(
            $this->id($payload, 'branchId'),
            'The document has no branch.',
            fn (int $id): ResolvedReference => $references->branch($id, $this->text($payload, 'branchName')),
            $reasons,
        );

        $supplier = $this->reference(
            $this->id($payload, 'supplierId'),
            'The document has no supplier.',
            fn (int $id): ResolvedReference => $references->supplier($id, $this->text($payload, 'supplierName')),
            $reasons,
        );

        $currency = $this->reference(
            $this->id($payload, 'currencyId'),
            'The document has no currency.',
            fn (int $id): ResolvedReference => $references->currency($id, $this->text($payload, 'currencyName')),
            $reasons,
        );

        // The detail gives the request numbers as one string.
        $requests = [];

        foreach (preg_split('/[\s,;]+/', (string) $this->text($payload, 'purchaseRequestNumbers'), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $number) {
            try {
                $requests[] = $references->sentDocument(SyncDocumentType::PurchaseRequest, $number);
            } catch (UnresolvedReference $unresolved) {
                $reasons[] = $unresolved->getMessage();
            }
        }

        /** @var list<array<string, mixed>> $lines */
        $lines = array_values(array_filter(is_array($payload['lines'] ?? null) ? $payload['lines'] : [], 'is_array'));

        if ($lines === []) {
            $reasons[] = 'The document has no lines.';
        }

        $draftLines = [];

        /** @var array<int, int> $seen target product detail id => line number */
        $seen = [];

        foreach ($lines as $index => $line) {
            $number = $index + 1;
            [$draftLine, $lineReasons] = $this->line($line, $number, $references, $seen);
            array_push($reasons, ...$lineReasons);

            if ($draftLine !== null) {
                $draftLines[] = $draftLine;
            }
        }

        $reasons = array_values(array_unique($reasons));

        if ($reasons !== [] || $branch === null || $supplier === null || $currency === null || $rate === null || $date === null || $requiredDate === null) {
            return SyncResolution::blocked($reasons);
        }

        /** @var array<string, mixed> $draft */
        $draft = json_decode((string) json_encode(new PurchaseOrderDraft(
            branchId: $branch->targetId,
            supplierId: $supplier->targetId,
            currencyId: $currency->targetId,
            rate: $this->whole($rate),
            date: $date,
            requiredDate: $requiredDate,
            lines: $draftLines,
            notes: $notes,
            footNote: $this->text($payload, 'footNote'),
            dueDays: is_int($payload['dueDays'] ?? null) && $payload['dueDays'] >= 0 ? $payload['dueDays'] : null,
            importDocument: ($payload['importDocument'] ?? false) === true,
            purchaseRequestNumbers: $requests,
        )), true);

        return SyncResolution::ready($draft);
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<int, int>  $seen
     * @return array{0: PurchaseOrderDraftLine|null, 1: list<string>}
     */
    private function line(array $line, int $number, ReferenceResolver $references, array &$seen): array
    {
        $prefix = sprintf('Line %d: ', $number);
        $reasons = [];

        $qty = $this->number($line, 'qty');
        $price = $this->number($line, 'price');
        $discount = $this->number($line, 'discount') ?? 0.0;
        $discountPercent = $this->number($line, 'discountPercent') ?? 0.0;
        $notes = $this->text($line, 'notes');

        if ($qty === null || $qty < 0) {
            $reasons[] = $prefix.'the quantity cannot be below zero.';
        }

        if ($price === null || $price < 0) {
            $reasons[] = $prefix.'the price cannot be below zero.';
        }

        if ($discount < 0) {
            $reasons[] = $prefix.'the discount cannot be below zero.';
        }

        if ($discountPercent < 0 || $discountPercent > 100) {
            $reasons[] = $prefix.'the discount percentage must be between 0 and 100.';
        }

        if ($notes !== null && mb_strlen($notes) > self::LINE_NOTES_MAX) {
            $reasons[] = $prefix.sprintf('its notes are longer than %d characters.', self::LINE_NOTES_MAX);
        }

        $code = $this->text($line, 'productCode');
        $unit = $this->text($line, 'uomName');
        $product = null;

        if ($code === null || $unit === null) {
            $reasons[] = $prefix.'it has no product code or unit.';
        } else {
            try {
                $product = $references->productDetail($code, $unit);
            } catch (UnresolvedReference $unresolved) {
                $reasons[] = $prefix.$unresolved->getMessage();
            }
        }

        if ($product !== null) {
            if (isset($seen[$product->targetId])) {
                $reasons[] = $prefix.sprintf('product %s (%s) is already on line %d.', $code, $unit, $seen[$product->targetId]);
            } else {
                $seen[$product->targetId] = $number;
            }
        }

        if ($reasons !== [] || $product === null || $qty === null || $price === null) {
            return [null, $reasons];
        }

        $vatValue = $this->number($line, 'vatValue');
        $dppValue = $this->number($line, 'dppValue');

        return [new PurchaseOrderDraftLine(
            productDetailId: $product->targetId,
            qty: $this->whole($qty),
            price: $this->whole($price),
            discount: $this->whole($discount),
            discountPercent: $this->whole($discountPercent),
            // The detail's VAT field is documented as a flag, but may carry
            // the rate: either way, more than zero means VAT applies.
            vat: ($this->number($line, 'vat') ?? 0.0) > 0 || ($vatValue ?? 0.0) > 0,
            vatValue: $vatValue === null ? null : $this->whole($vatValue),
            dppValue: $dppValue === null ? null : $this->whole($dppValue),
            notes: $notes,
        ), []];
    }

    public function create(EsbConnectionScope $target, array $draft): ?string
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = is_array($draft['lines'] ?? null) ? array_values(array_filter($draft['lines'], 'is_array')) : [];

        /** @var list<string> $requests */
        $requests = array_values(array_filter(
            is_array($draft['purchaseRequestNumbers'] ?? null) ? $draft['purchaseRequestNumbers'] : [],
            static fn (mixed $number): bool => is_string($number) && $number !== '',
        ));

        return $target->make(PurchaseOrderSource::class)->createPurchaseOrder(new PurchaseOrderDraft(
            branchId: (int) ($draft['branchId'] ?? 0),
            supplierId: (int) ($draft['supplierId'] ?? 0),
            currencyId: (int) ($draft['currencyId'] ?? 0),
            rate: $this->whole($this->number($draft, 'rate') ?? 0.0),
            date: (string) ($draft['date'] ?? ''),
            requiredDate: (string) ($draft['requiredDate'] ?? ''),
            lines: array_map(fn (array $line): PurchaseOrderDraftLine => new PurchaseOrderDraftLine(
                productDetailId: (int) ($line['productDetailId'] ?? 0),
                qty: $this->whole($this->number($line, 'qty') ?? 0.0),
                price: $this->whole($this->number($line, 'price') ?? 0.0),
                discount: $this->whole($this->number($line, 'discount') ?? 0.0),
                discountPercent: $this->whole($this->number($line, 'discountPercent') ?? 0.0),
                vat: ($line['vat'] ?? false) === true,
                vatValue: ($value = $this->number($line, 'vatValue')) === null ? null : $this->whole($value),
                dppValue: ($value = $this->number($line, 'dppValue')) === null ? null : $this->whole($value),
                notes: $this->text($line, 'notes'),
            ), $lines),
            notes: $this->text($draft, 'notes'),
            footNote: $this->text($draft, 'footNote'),
            dueDays: is_int($draft['dueDays'] ?? null) ? $draft['dueDays'] : null,
            importDocument: ($draft['importDocument'] ?? false) === true,
            purchaseRequestNumbers: $requests,
        ));
    }

    public function authorize(EsbConnectionScope $target, string $number): void
    {
        $target->make(PurchaseOrderSource::class)->decidePurchaseOrder($number, ApprovalDecision::Authorize);
    }

    public function isAuthorizedAtSource(SyncDocument $document): bool
    {
        return in_array(ReferenceResolver::normalise($document->source_status_name), self::AUTHORIZED_STATUS_NAMES, true);
    }

    /**
     * @param  callable(int): ResolvedReference  $resolve
     * @param  list<string>  $reasons
     */
    private function reference(?int $sourceId, string $missing, callable $resolve, array &$reasons): ?ResolvedReference
    {
        if ($sourceId === null) {
            $reasons[] = $missing;

            return null;
        }

        try {
            return $resolve($sourceId);
        } catch (UnresolvedReference $unresolved) {
            $reasons[] = $unresolved->getMessage();

            return null;
        }
    }

    private function whole(float $value): int|float
    {
        return floor($value) === $value && abs($value) < PHP_INT_MAX ? (int) $value : $value;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function number(array $values, string $key): ?float
    {
        $value = $values[$key] ?? null;

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function text(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function id(array $values, string $key): ?int
    {
        $value = $values[$key] ?? null;

        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function date(array $values, string $key): ?string
    {
        $value = $this->text($values, $key);

        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? substr($value, 0, 10) : null;
    }
}
