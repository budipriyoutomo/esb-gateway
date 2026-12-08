<?php

namespace App\Sync\Types;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\SimplePurchaseDraft;
use App\Domain\Canonical\SimplePurchaseDraftCost;
use App\Domain\Canonical\SimplePurchaseDraftLine;
use App\Domain\Canonical\SimplePurchaseQuery;
use App\Integrations\Contracts\SimplePurchaseSource;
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
 * Simple (cash) purchases (TODO-sync-transaksi.md Phase 5.3).
 *
 * B1 "match by code": the branch by its code, the location by its name at
 * the target branch, the supplier by its code, the currency by its sign,
 * each line's product by its code and unit, a line's tax by its name and
 * rate. A cash purchase's account and every cost's account must be active on
 * the target. Prices, discounts and tax figures are copied as the source has
 * them. The copy is always created as a draft and authorized afterwards, like
 * the other types.
 *
 * A cost center, a project, or expiry dates block the purchase. The
 * supplier's contact person, attachments, and the purchase payments listed
 * against it are not synced.
 */
final class SimplePurchaseSync implements SyncableDocument
{
    private const HEADER_FIELDS = [
        'number', 'supplierInvoiceNumber', 'date', 'dueDate', 'dueDays', 'branchId', 'locationId',
        'supplierId', 'paymentId', 'cashAccountNumber', 'currencyId', 'rate', 'costCenterId',
        'projectId', 'notes', 'hasExpirations',
    ];

    private const LINE_FIELDS = [
        'productDetailId', 'productCode', 'uomName', 'qty', 'price', 'discount', 'discountPercent',
        'taxId', 'taxRate', 'vat', 'vatValue', 'dppValue', 'luxuryItem', 'pricelistPrice', 'notes',
    ];

    private const COST_FIELDS = ['accountNumber', 'amount', 'notes'];

    private const NUMBER_FIELDS = [
        'qty', 'price', 'discount', 'discountPercent', 'taxRate', 'vat', 'vatValue', 'dppValue',
        'pricelistPrice', 'amount', 'rate',
    ];

    /** The vendor's caps on a create: additional info, line and cost notes. */
    private const NOTES_MAX = 1000;

    private const ROW_NOTES_MAX = 200;

    /**
     * Source status names that mean "authorized" (B4). The ESB names
     * `Authorized` (3) by example; a paid or closed purchase is assumed to
     * have been authorized first (TBD). Any other name leaves the target's
     * copy a draft.
     */
    private const AUTHORIZED_STATUS_NAMES = ['AUTHORIZED', 'PAID', 'CLOSED'];

    public function type(): SyncDocumentType
    {
        return SyncDocumentType::SimplePurchase;
    }

    /**
     * The list takes a single branch, so a pull of several branches reads
     * each in turn.
     */
    public function listPage(EsbConnectionScope $source, SyncPullFilter $filter, int $page, int $limit): SyncListPage
    {
        $items = [];
        $total = 0;
        $more = false;

        foreach ($filter->branchIds === [] ? [null] : $filter->branchIds as $branchId) {
            $result = $source->make(SimplePurchaseSource::class)->listSimplePurchases(new SimplePurchaseQuery(
                page: $page,
                limit: min($limit, SimplePurchaseQuery::MAX_LIMIT),
                dateFrom: $filter->dateFrom,
                dateTo: $filter->dateTo,
                branchId: $branchId,
            ));

            foreach ($result->simplePurchases as $summary) {
                if (trim($summary->number) === '') {
                    continue;
                }

                $items[] = new SyncListItem(
                    number: $summary->number,
                    date: $summary->date,
                    branchId: $summary->branchId ?? $branchId,
                    branchName: $summary->branchName,
                    statusId: $summary->statusId,
                    statusName: $summary->statusName,
                );
            }

            $total += $result->pagination !== null ? $result->pagination->count : count($result->simplePurchases);
            $more = $more || ($result->pagination?->hasMorePages() ?? false);
        }

        return new SyncListPage(items: $items, total: $total, hasMorePages: $more);
    }

    public function fetch(EsbConnectionScope $source, string $number): array
    {
        $purchase = $source->make(SimplePurchaseSource::class)->findSimplePurchase($number);

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode($purchase), true);

        return $payload;
    }

    public function fingerprint(array $payload): array
    {
        $header = $this->numbers(array_intersect_key($payload, array_flip(self::HEADER_FIELDS)));

        foreach (['lines' => self::LINE_FIELDS, 'costs' => self::COST_FIELDS] as $key => $fields) {
            $header[$key] = array_values(array_map(
                fn (mixed $row): array => $this->numbers(is_array($row) ? array_intersect_key($row, array_flip($fields)) : []),
                is_array($payload[$key] ?? null) ? $payload[$key] : [],
            ));
        }

        return $header;
    }

    /**
     * Sorted keys, and 20 and 20.0 are the same number.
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

        foreach ([
            ['costCenterId', 'costCenterName', 'Cost center "%s": matching cost centers in %s is not supported yet.'],
            ['projectId', 'projectName', 'Project "%s": matching projects in %s is not supported yet.'],
        ] as [$idField, $nameField, $message]) {
            $name = $this->text($payload, $nameField);

            if ($name !== null || $this->id($payload, $idField) !== null) {
                $reasons[] = sprintf($message, $name ?? '#'.$this->id($payload, $idField), $target);
            }
        }

        if (($payload['hasExpirations'] ?? false) === true) {
            $reasons[] = 'The lines carry expiry dates: syncing them is not supported yet.';
        }

        $payment = $payload['paymentId'] ?? null;

        if ($payment !== SimplePurchaseDraft::PAYMENT_CASH && $payment !== SimplePurchaseDraft::PAYMENT_CREDIT) {
            $reasons[] = 'The payment method is neither cash nor credit.';
            $payment = null;
        }

        $date = $this->date($payload, 'date');

        if ($date === null) {
            $reasons[] = 'The document has no date.';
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

        $location = $branch === null ? null : $this->reference(
            $this->id($payload, 'locationId'),
            'The document has no location.',
            fn (int $id): ResolvedReference => $references->location($id, $this->text($payload, 'locationName'), $branch),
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

        // Only a cash purchase is paid from an account.
        $cashAccount = null;

        if ($payment === SimplePurchaseDraft::PAYMENT_CASH) {
            $cashAccount = $this->text($payload, 'cashAccountNumber');

            if ($cashAccount === null) {
                $reasons[] = 'A cash purchase needs the cash account it is paid from.';
            } else {
                try {
                    $references->account($cashAccount);
                } catch (UnresolvedReference $unresolved) {
                    $reasons[] = 'Cash account: '.$unresolved->getMessage();
                }
            }
        }

        /** @var list<array<string, mixed>> $lines */
        $lines = array_values(array_filter(is_array($payload['lines'] ?? null) ? $payload['lines'] : [], 'is_array'));

        /** @var list<array<string, mixed>> $sourceCosts */
        $sourceCosts = array_values(array_filter(is_array($payload['costs'] ?? null) ? $payload['costs'] : [], 'is_array'));

        if ($lines === [] && $sourceCosts === []) {
            $reasons[] = 'The document has no lines or costs.';
        }

        $draftLines = [];

        /** @var array<int, int> $seen target product detail id => line number */
        $seen = [];

        foreach ($lines as $index => $line) {
            [$draftLine, $lineReasons] = $this->line($line, $index + 1, $references, $seen);
            array_push($reasons, ...$lineReasons);

            if ($draftLine !== null) {
                $draftLines[] = $draftLine;
            }
        }

        $costs = [];

        foreach ($sourceCosts as $index => $cost) {
            $prefix = sprintf('Cost %d: ', $index + 1);
            $account = (string) $this->text($cost, 'accountNumber');
            $costNotes = $this->text($cost, 'notes');

            if ($costNotes !== null && mb_strlen($costNotes) > self::ROW_NOTES_MAX) {
                $reasons[] = $prefix.sprintf('its notes are longer than %d characters.', self::ROW_NOTES_MAX);

                continue;
            }

            try {
                $references->account($account);
                $costs[] = new SimplePurchaseDraftCost($account, $this->whole($this->number($cost, 'amount') ?? 0.0), $costNotes);
            } catch (UnresolvedReference $unresolved) {
                $reasons[] = $prefix.$unresolved->getMessage();
            }
        }

        $reasons = array_values(array_unique($reasons));

        if ($reasons !== [] || $branch === null || $location === null || $supplier === null || $currency === null
            || $payment === null || $rate === null || $date === null) {
            return SyncResolution::blocked($reasons);
        }

        /** @var array<string, mixed> $draft */
        $draft = json_decode((string) json_encode(new SimplePurchaseDraft(
            branchId: $branch->targetId,
            locationId: $location->targetId,
            supplierId: $supplier->targetId,
            currencyId: $currency->targetId,
            rate: $this->whole($rate),
            date: $date,
            paymentId: $payment,
            lines: $draftLines,
            costs: $costs,
            notes: $notes,
            cashAccountNumber: $cashAccount,
            dueDate: $this->date($payload, 'dueDate'),
            dueDays: is_int($payload['dueDays'] ?? null) && $payload['dueDays'] >= 0 ? $payload['dueDays'] : null,
            supplierInvoiceNumber: $this->text($payload, 'supplierInvoiceNumber'),
        )), true);

        return SyncResolution::ready($draft);
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<int, int>  $seen
     * @return array{0: SimplePurchaseDraftLine|null, 1: list<string>}
     */
    private function line(array $line, int $number, ReferenceResolver $references, array &$seen): array
    {
        $prefix = sprintf('Line %d: ', $number);
        $reasons = [];

        $qty = $this->number($line, 'qty');
        $price = $this->number($line, 'price') ?? 0.0;
        $discount = $this->number($line, 'discount') ?? 0.0;
        $discountPercent = $this->number($line, 'discountPercent') ?? 0.0;
        $notes = $this->text($line, 'notes');

        if ($qty === null || $qty <= 0) {
            $reasons[] = $prefix.'the quantity must be more than zero.';
        }

        if ($price < 0) {
            $reasons[] = $prefix.'the price cannot be below zero.';
        }

        if ($discount < 0) {
            $reasons[] = $prefix.'the discount cannot be below zero.';
        }

        if ($discountPercent < 0 || $discountPercent > 100) {
            $reasons[] = $prefix.'the discount percentage must be between 0 and 100.';
        }

        foreach (['vat', 'vatValue', 'dppValue', 'pricelistPrice'] as $field) {
            if (($this->number($line, $field) ?? 0.0) < 0) {
                $reasons[] = $prefix.'the tax figures cannot be below zero.';

                break;
            }
        }

        if ($notes !== null && mb_strlen($notes) > self::ROW_NOTES_MAX) {
            $reasons[] = $prefix.sprintf('its notes are longer than %d characters.', self::ROW_NOTES_MAX);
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

        // The vendor requires each product detail at most once.
        if ($product !== null) {
            if (isset($seen[$product->targetId])) {
                $reasons[] = $prefix.sprintf('product %s (%s) is already on line %d.', $code, $unit, $seen[$product->targetId]);
            } else {
                $seen[$product->targetId] = $number;
            }
        }

        if ($reasons !== [] || $product === null || $qty === null) {
            return [null, $reasons];
        }

        return [new SimplePurchaseDraftLine(
            productDetailId: $product->targetId,
            qty: $this->whole($qty),
            price: $this->whole($price),
            discount: $this->whole($discount),
            discountPercent: $this->whole($discountPercent),
            taxId: $tax?->targetId,
            taxRate: $this->optional($line, 'taxRate'),
            vat: $this->optional($line, 'vat'),
            vatValue: $this->optional($line, 'vatValue'),
            dppValue: $this->optional($line, 'dppValue'),
            luxuryItem: ($line['luxuryItem'] ?? false) === true,
            pricelistPrice: $this->optional($line, 'pricelistPrice'),
            notes: $notes,
        ), []];
    }

    public function create(EsbConnectionScope $target, array $draft): ?string
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = is_array($draft['lines'] ?? null) ? array_values(array_filter($draft['lines'], 'is_array')) : [];

        /** @var list<array<string, mixed>> $costs */
        $costs = is_array($draft['costs'] ?? null) ? array_values(array_filter($draft['costs'], 'is_array')) : [];

        return $target->make(SimplePurchaseSource::class)->createSimplePurchase(new SimplePurchaseDraft(
            branchId: (int) ($draft['branchId'] ?? 0),
            locationId: (int) ($draft['locationId'] ?? 0),
            supplierId: (int) ($draft['supplierId'] ?? 0),
            currencyId: (int) ($draft['currencyId'] ?? 0),
            rate: $this->whole($this->number($draft, 'rate') ?? 0.0),
            date: (string) ($draft['date'] ?? ''),
            paymentId: (int) ($draft['paymentId'] ?? 0),
            lines: array_map(fn (array $line): SimplePurchaseDraftLine => new SimplePurchaseDraftLine(
                productDetailId: (int) ($line['productDetailId'] ?? 0),
                qty: $this->whole($this->number($line, 'qty') ?? 0.0),
                price: $this->whole($this->number($line, 'price') ?? 0.0),
                discount: $this->whole($this->number($line, 'discount') ?? 0.0),
                discountPercent: $this->whole($this->number($line, 'discountPercent') ?? 0.0),
                taxId: is_int($line['taxId'] ?? null) ? $line['taxId'] : null,
                taxRate: $this->optional($line, 'taxRate'),
                vat: $this->optional($line, 'vat'),
                vatValue: $this->optional($line, 'vatValue'),
                dppValue: $this->optional($line, 'dppValue'),
                luxuryItem: ($line['luxuryItem'] ?? false) === true,
                pricelistPrice: $this->optional($line, 'pricelistPrice'),
                notes: $this->text($line, 'notes'),
            ), $lines),
            costs: array_map(fn (array $cost): SimplePurchaseDraftCost => new SimplePurchaseDraftCost(
                accountNumber: (string) ($cost['accountNumber'] ?? ''),
                amount: $this->whole($this->number($cost, 'amount') ?? 0.0),
                notes: $this->text($cost, 'notes'),
            ), $costs),
            notes: $this->text($draft, 'notes'),
            cashAccountNumber: $this->text($draft, 'cashAccountNumber'),
            dueDate: $this->text($draft, 'dueDate'),
            dueDays: is_int($draft['dueDays'] ?? null) ? $draft['dueDays'] : null,
            supplierInvoiceNumber: $this->text($draft, 'supplierInvoiceNumber'),
        ));
    }

    public function authorize(EsbConnectionScope $target, string $number): void
    {
        $target->make(SimplePurchaseSource::class)->decideSimplePurchase($number, ApprovalDecision::Authorize);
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
