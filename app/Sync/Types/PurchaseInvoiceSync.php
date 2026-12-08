<?php

namespace App\Sync\Types;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\PurchaseInvoiceDraft;
use App\Domain\Canonical\PurchaseInvoiceDraftCost;
use App\Domain\Canonical\PurchaseInvoiceDraftLine;
use App\Domain\Canonical\PurchaseInvoiceQuery;
use App\Domain\Canonical\PurchaseInvoiceSummary;
use App\Integrations\Contracts\PurchaseInvoiceSource;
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
 * Purchase invoices (TODO-sync-transaksi.md Phase 5.3).
 *
 * B1 "match by code": the supplier by its code, the currency by its sign,
 * each line's product by its code and unit; each cost's account must be
 * active on the target. Every line points at the document it is invoiced
 * from -- a goods receipt, or the purchase order itself when the line's
 * reference is the order's number (TBD: inferred, not documented) -- so that
 * document is sent first and its target number is used (Usulan §6.8). The
 * create takes no branch: the ERP follows the references.
 *
 * Prices, discounts, tax figures and totals are copied as the source has
 * them; a line's extra tax (`taxID`) is matched by its name and rate. A cost
 * center, a project, or unverified payable lines block the invoice.
 * Attachments are not synced.
 */
final class PurchaseInvoiceSync implements SyncableDocument
{
    private const HEADER_FIELDS = [
        'number', 'supplierInvoiceNumber', 'taxInvoiceNumber', 'date', 'dueDate', 'dueDays',
        'supplierId', 'currencyId', 'rate', 'referenceTotal', 'costTotal', 'total', 'notes',
        'hasUnverifiedDetails',
    ];

    private const LINE_FIELDS = [
        'productDetailId', 'productCode', 'uomName', 'referenceNumber', 'purchaseOrderNumber',
        'qty', 'qtyGoods', 'price', 'discount', 'discountPercent', 'taxId', 'taxRate', 'vatValue',
        'vatTotal', 'luxuryItem', 'poPrice', 'poDiscount', 'costCenterId', 'projectId',
    ];

    private const NUMBER_FIELDS = [
        'qty', 'qtyGoods', 'price', 'discount', 'discountPercent', 'taxRate', 'vatValue', 'vatTotal',
        'poPrice', 'poDiscount', 'amount', 'rate', 'referenceTotal', 'costTotal', 'total',
    ];

    /** The vendor's cap on a create's additional info. */
    private const NOTES_MAX = 1000;

    /**
     * Source status names that mean "authorized" (B4). The vendor documents
     * no purchase invoice statuses; a paid or closed invoice is assumed to
     * have been authorized first (TBD). Any other name leaves the target's
     * copy a draft.
     */
    private const AUTHORIZED_STATUS_NAMES = ['AUTHORIZED', 'PAID', 'CLOSED'];

    public function type(): SyncDocumentType
    {
        return SyncDocumentType::PurchaseInvoice;
    }

    public function listPage(EsbConnectionScope $source, SyncPullFilter $filter, int $page, int $limit): SyncListPage
    {
        $result = $source->make(PurchaseInvoiceSource::class)->listPurchaseInvoices(new PurchaseInvoiceQuery(
            page: $page,
            limit: $limit,
            dateFrom: $filter->dateFrom,
            dateTo: $filter->dateTo,
            branchIds: $filter->branchIds,
        ));

        $items = array_map(
            static fn (PurchaseInvoiceSummary $summary): SyncListItem => new SyncListItem(
                number: $summary->number,
                date: $summary->date,
                branchId: $summary->branchId,
                branchName: $summary->branchName,
                statusId: $summary->statusId,
                statusName: $summary->statusName,
            ),
            array_values(array_filter($result->purchaseInvoices, static fn (PurchaseInvoiceSummary $summary): bool => trim($summary->number) !== '')),
        );

        return new SyncListPage(
            items: $items,
            total: $result->pagination !== null ? $result->pagination->count : count($items),
            hasMorePages: $result->pagination?->hasMorePages() ?? false,
        );
    }

    public function fetch(EsbConnectionScope $source, string $number): array
    {
        $invoice = $source->make(PurchaseInvoiceSource::class)->findPurchaseInvoice($number);

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode($invoice), true);

        return $payload;
    }

    public function fingerprint(array $payload): array
    {
        $header = $this->numbers(array_intersect_key($payload, array_flip(self::HEADER_FIELDS)));

        $header['lines'] = array_values(array_map(
            fn (mixed $line): array => $this->numbers(is_array($line) ? array_intersect_key($line, array_flip(self::LINE_FIELDS)) : []),
            is_array($payload['lines'] ?? null) ? $payload['lines'] : [],
        ));

        $header['costs'] = array_values(array_map(
            fn (mixed $cost): array => $this->numbers(is_array($cost) ? array_intersect_key($cost, array_flip(['accountNumber', 'amount'])) : []),
            is_array($payload['costs'] ?? null) ? $payload['costs'] : [],
        ));

        return $header;
    }

    /**
     * Sorted keys, and 200 and 200.0 are the same number.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function numbers(array $fields): array
    {
        foreach (self::NUMBER_FIELDS as $field) {
            if (is_numeric($fields[$field] ?? null)) {
                $fields[$field] = (float) $fields[$field];
            }
        }

        ksort($fields);

        return $fields;
    }

    public function resolve(array $payload, string $sourceNumber, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $target = $references->targetName();

        if (($payload['hasUnverifiedDetails'] ?? false) === true) {
            $reasons[] = 'The invoice has unverified payable lines: syncing them is not supported yet.';
        }

        $date = $this->date($payload, 'date');
        $dueDate = $this->date($payload, 'dueDate');

        if ($date === null) {
            $reasons[] = 'The document has no date.';
        }

        if ($dueDate === null) {
            $reasons[] = 'The document has no due date.';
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

        /** @var list<array<string, mixed>> $lines */
        $lines = array_values(array_filter(is_array($payload['lines'] ?? null) ? $payload['lines'] : [], 'is_array'));

        if ($lines === []) {
            $reasons[] = 'The document has no lines.';
        }

        $draftLines = [];

        foreach ($lines as $index => $line) {
            [$draftLine, $lineReasons] = $this->line($line, $index + 1, $references, $target);
            array_push($reasons, ...$lineReasons);

            if ($draftLine !== null) {
                $draftLines[] = $draftLine;
            }
        }

        $costs = [];

        /** @var list<array<string, mixed>> $sourceCosts */
        $sourceCosts = array_values(array_filter(is_array($payload['costs'] ?? null) ? $payload['costs'] : [], 'is_array'));

        foreach ($sourceCosts as $index => $cost) {
            $account = (string) $this->text($cost, 'accountNumber');

            try {
                $references->account($account);
                $costs[] = new PurchaseInvoiceDraftCost($account, $this->whole($this->number($cost, 'amount') ?? 0.0));
            } catch (UnresolvedReference $unresolved) {
                $reasons[] = sprintf('Cost %d: %s', $index + 1, $unresolved->getMessage());
            }
        }

        $reasons = array_values(array_unique($reasons));

        if ($reasons !== [] || $supplier === null || $currency === null || $rate === null || $date === null || $dueDate === null) {
            return SyncResolution::blocked($reasons);
        }

        /** @var array<string, mixed> $draft */
        $draft = json_decode((string) json_encode(new PurchaseInvoiceDraft(
            supplierId: $supplier->targetId,
            currencyId: $currency->targetId,
            rate: $this->whole($rate),
            date: $date,
            dueDate: $dueDate,
            lines: $draftLines,
            costs: $costs,
            notes: $notes,
            supplierInvoiceNumber: $this->text($payload, 'supplierInvoiceNumber'),
            taxInvoiceNumber: $this->text($payload, 'taxInvoiceNumber'),
            dueDays: is_int($payload['dueDays'] ?? null) && $payload['dueDays'] >= 0 ? $payload['dueDays'] : null,
            referenceTotal: $this->optional($payload, 'referenceTotal'),
            costTotal: $this->optional($payload, 'costTotal'),
            total: $this->optional($payload, 'total'),
        )), true);

        return SyncResolution::ready($draft);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{0: PurchaseInvoiceDraftLine|null, 1: list<string>}
     */
    private function line(array $line, int $number, ReferenceResolver $references, string $target): array
    {
        $prefix = sprintf('Line %d: ', $number);
        $reasons = [];

        foreach ([
            ['costCenterId', 'costCenterName', 'cost center "%s": matching cost centers in %s is not supported yet.'],
            ['projectId', 'projectName', 'project "%s": matching projects in %s is not supported yet.'],
        ] as [$idField, $nameField, $message]) {
            $name = $this->text($line, $nameField);

            if ($name !== null || $this->id($line, $idField) !== null) {
                $reasons[] = $prefix.sprintf($message, $name ?? '#'.$this->id($line, $idField), $target);
            }
        }

        $qty = $this->number($line, 'qty');
        $qtyGoods = $this->number($line, 'qtyGoods');
        $price = $this->number($line, 'price');
        $discount = $this->number($line, 'discount') ?? 0.0;
        $discountPercent = $this->number($line, 'discountPercent') ?? 0.0;

        if ($qty === null || $qty <= 0) {
            $reasons[] = $prefix.'the quantity must be more than zero.';
        }

        if ($qtyGoods === null || $qtyGoods <= 0) {
            $reasons[] = $prefix.'the received quantity must be more than zero.';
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

        // A line invoiced straight from an order has the order's number as
        // its reference; otherwise the reference is a goods receipt.
        $reference = $this->text($line, 'referenceNumber');
        $targetReference = null;

        if ($reference === null) {
            $reasons[] = $prefix.'it has no reference document.';
        } else {
            $type = $reference === $this->text($line, 'purchaseOrderNumber')
                ? SyncDocumentType::PurchaseOrder
                : SyncDocumentType::GoodsReceipt;

            try {
                $targetReference = $references->sentDocument($type, $reference);
            } catch (UnresolvedReference $unresolved) {
                $reasons[] = $prefix.$unresolved->getMessage();
            }
        }

        $tax = null;
        $sourceTax = $this->id($line, 'taxId');

        if ($sourceTax !== null) {
            try {
                $tax = $references->tax($sourceTax, $this->text($line, 'taxName'));
            } catch (UnresolvedReference $unresolved) {
                $reasons[] = $prefix.$unresolved->getMessage();
            }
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

        if ($reasons !== [] || $targetReference === null || $product === null || $qty === null || $qtyGoods === null || $price === null) {
            return [null, $reasons];
        }

        return [new PurchaseInvoiceDraftLine(
            referenceNumber: $targetReference,
            productDetailId: $product->targetId,
            qty: $this->whole($qty),
            qtyGoods: $this->whole($qtyGoods),
            price: $this->whole($price),
            discount: $this->whole($discount),
            discountPercent: $this->whole($discountPercent),
            taxId: $tax?->targetId,
            taxRate: $this->optional($line, 'taxRate'),
            vatValue: $this->optional($line, 'vatValue'),
            vatTotal: $this->optional($line, 'vatTotal'),
            luxuryItem: ($line['luxuryItem'] ?? false) === true,
            poPrice: $this->optional($line, 'poPrice'),
            poDiscount: $this->optional($line, 'poDiscount'),
        ), []];
    }

    public function create(EsbConnectionScope $target, array $draft): ?string
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = is_array($draft['lines'] ?? null) ? array_values(array_filter($draft['lines'], 'is_array')) : [];

        /** @var list<array<string, mixed>> $costs */
        $costs = is_array($draft['costs'] ?? null) ? array_values(array_filter($draft['costs'], 'is_array')) : [];

        return $target->make(PurchaseInvoiceSource::class)->createPurchaseInvoice(new PurchaseInvoiceDraft(
            supplierId: (int) ($draft['supplierId'] ?? 0),
            currencyId: (int) ($draft['currencyId'] ?? 0),
            rate: $this->whole($this->number($draft, 'rate') ?? 0.0),
            date: (string) ($draft['date'] ?? ''),
            dueDate: (string) ($draft['dueDate'] ?? ''),
            lines: array_map(fn (array $line): PurchaseInvoiceDraftLine => new PurchaseInvoiceDraftLine(
                referenceNumber: (string) ($line['referenceNumber'] ?? ''),
                productDetailId: (int) ($line['productDetailId'] ?? 0),
                qty: $this->whole($this->number($line, 'qty') ?? 0.0),
                qtyGoods: $this->whole($this->number($line, 'qtyGoods') ?? 0.0),
                price: $this->whole($this->number($line, 'price') ?? 0.0),
                discount: $this->whole($this->number($line, 'discount') ?? 0.0),
                discountPercent: $this->whole($this->number($line, 'discountPercent') ?? 0.0),
                taxId: is_int($line['taxId'] ?? null) ? $line['taxId'] : null,
                taxRate: $this->optional($line, 'taxRate'),
                vatValue: $this->optional($line, 'vatValue'),
                vatTotal: $this->optional($line, 'vatTotal'),
                luxuryItem: ($line['luxuryItem'] ?? false) === true,
                poPrice: $this->optional($line, 'poPrice'),
                poDiscount: $this->optional($line, 'poDiscount'),
            ), $lines),
            costs: array_map(fn (array $cost): PurchaseInvoiceDraftCost => new PurchaseInvoiceDraftCost(
                accountNumber: (string) ($cost['accountNumber'] ?? ''),
                amount: $this->whole($this->number($cost, 'amount') ?? 0.0),
            ), $costs),
            notes: $this->text($draft, 'notes'),
            supplierInvoiceNumber: $this->text($draft, 'supplierInvoiceNumber'),
            taxInvoiceNumber: $this->text($draft, 'taxInvoiceNumber'),
            dueDays: is_int($draft['dueDays'] ?? null) ? $draft['dueDays'] : null,
            referenceTotal: $this->optional($draft, 'referenceTotal'),
            costTotal: $this->optional($draft, 'costTotal'),
            total: $this->optional($draft, 'total'),
        ));
    }

    public function authorize(EsbConnectionScope $target, string $number): void
    {
        $target->make(PurchaseInvoiceSource::class)->decidePurchaseInvoice($number, ApprovalDecision::Authorize);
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
    private function optional(array $values, string $key): int|float|null
    {
        $value = $this->number($values, $key);

        return $value === null ? null : $this->whole($value);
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
