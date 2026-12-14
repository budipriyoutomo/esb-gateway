<?php

namespace App\Sync\Masters\Types;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\LookupKind;
use App\Domain\Canonical\LookupQuery;
use App\Domain\Canonical\PricelistDraft;
use App\Domain\Canonical\PricelistDraftLine;
use App\Domain\Canonical\PricelistEntry;
use App\Domain\Canonical\PricelistQuery;
use App\Domain\Canonical\TempPricelist;
use App\Domain\Canonical\TempPricelistQuery;
use App\Integrations\Contracts\LookupSource;
use App\Integrations\Contracts\PricelistSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Responses\EsbFieldError;
use App\Sync\Masters\SyncableMaster;
use App\Sync\Masters\SyncFieldDifference;
use App\Sync\Masters\SyncMasterListItem;
use App\Sync\Masters\SyncMasterListPage;
use App\Sync\Masters\SyncMasterNotWritten;
use App\Sync\Masters\SyncMasterTargetRecord;
use App\Sync\Masters\SyncMasterType;
use App\Sync\Masters\SyncMasterWriteUnconfirmed;
use App\Sync\ReferenceResolver;
use App\Sync\ResolvedReference;
use App\Sync\SyncResolution;
use App\Sync\UnresolvedReference;

/**
 * Supplier prices (the active pricelist) in a master sync (ADR-036,
 * TODO-master-sync.md M4).
 *
 * Key: supplier code, product code, unit, currency sign and price date. The
 * list rows carry supplier and currency ids and names only, and names may
 * differ between the two databases, so each side's code and sign are read
 * from that side's own lookup lists (once per run). A supplier without a
 * code is keyed by its name. Such a supplier, when active at the source, is
 * matched in the target by name (ReferenceResolver::supplierByCodeOrName(),
 * ADR-038), and every target price is also indexed under its supplier's
 * name so that key finds it; an inactive one stays blocked. The price date
 * is part of the key, as for customer prices: a price from another date is
 * another row.
 *
 * Create = propose (POST /pricelist) and authorize that proposal at once
 * (owner, 2026-12-08). The ERP answers the proposal without a number, so the
 * waiting proposals are read before and after: the one new proposal whose
 * detail is this price is authorized. Anything else — none, several, or an
 * authorize that fails — leaves the send unconfirmed with the proposal
 * named; the proposal is never deleted.
 *
 * Update = PUT /pricelist/{id} on the matched active price (owner,
 * 2026-12-09). Whether a list row's `ID` is the id that endpoint takes is
 * undocumented (open-questions 2.4), so the price is read by that id first
 * and must be the same supplier, product detail and currency; otherwise
 * nothing is sent.
 */
final class PricelistMaster implements SyncableMaster
{
    private const PAGE_SIZE = 100;

    /** A bound on the target read: PAGE_SIZE × this many prices. */
    private const MAX_TARGET_PAGES = 100;

    /** A bound on reading the waiting proposals: PAGE_SIZE × this many. */
    private const MAX_PROPOSAL_PAGES = 20;

    /** Enough for a whole supplier or currency list in one read (LookupPage pages it). */
    private const WHOLE_LIST_LIMIT = 100000;

    private const WAITING_FOR_APPROVAL = 38;

    /** @var array<string, array<string, list<SyncMasterTargetRecord>>> target records by connection, then key */
    private array $targetByKey = [];

    /** @var array<string, array<int, string>> codes by connection and lookup kind, then id */
    private array $codes = [];

    public function type(): SyncMasterType
    {
        return SyncMasterType::Pricelist;
    }

    public function listPage(EsbConnectionScope $source, int $page, int $limit): SyncMasterListPage
    {
        $result = $source->make(PricelistSource::class)->listPrices(new PricelistQuery(page: $page, limit: $limit));

        $items = [];

        foreach ($result->entries as $entry) {
            if ($entry->rowId === null) {
                continue;
            }

            $payload = $this->payloadOf($source, $entry);
            $items[] = new SyncMasterListItem($entry->rowId, $this->label($payload), $payload);
        }

        return new SyncMasterListPage(
            $items,
            $result->pagination->count ?? count($items),
            $result->pagination?->hasMorePages() ?? false,
        );
    }

    public function fetch(EsbConnectionScope $source, SyncMasterListItem $item): array
    {
        return $item->payload ?? ['id' => $item->sourceId];
    }

    public function key(array $payload): string
    {
        $code = mb_strtoupper(self::spaced($payload['supplierCode'] ?? null));

        return $this->keyFor($code !== '' ? $code : self::nameKey($payload), $payload);
    }

    /**
     * The supplier part of a key, by the supplier's name ('' for no name).
     *
     * @param  array<string, mixed>  $payload
     */
    private static function nameKey(array $payload): string
    {
        $name = mb_strtolower(self::spaced($payload['supplierName'] ?? null));

        return $name !== '' ? 'name:'.$name : '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function keyFor(string $supplier, array $payload): string
    {
        $product = mb_strtoupper(trim((string) ($payload['productCode'] ?? '')));

        if ($supplier === '' || $product === '') {
            return '';
        }

        return implode('|', [
            $supplier,
            $product,
            self::unitKey($payload['unit'] ?? null),
            mb_strtoupper(trim(self::currencyOf($payload))),
            self::date($payload['priceDate'] ?? null),
        ]);
    }

    public function label(array $payload): string
    {
        return sprintf(
            '%s — %s %s (%s, %s) from %s',
            self::spaced($payload['supplierName'] ?? null),
            trim((string) ($payload['productCode'] ?? '')),
            trim((string) ($payload['productName'] ?? '')),
            trim((string) ($payload['unit'] ?? '')),
            trim(self::currencyOf($payload)),
            self::date($payload['priceDate'] ?? null),
        );
    }

    public function fingerprint(array $payload): array
    {
        return [
            'supplierCode' => $payload['supplierCode'] ?? null,
            'supplierName' => $payload['supplierName'] ?? null,
            'productCode' => $payload['productCode'] ?? null,
            'unit' => $payload['unit'] ?? null,
            'currencySign' => $payload['currencySign'] ?? null,
            'currencyName' => $payload['currencyName'] ?? null,
            'price' => self::amountText($payload['price'] ?? null),
            'priceDate' => $payload['priceDate'] ?? null,
            'expireDate' => $payload['expireDate'] ?? null,
            'branches' => $payload['branches'] ?? null,
        ];
    }

    public function resolve(array $payload, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $supplier = $product = $currency = null;
        $code = trim((string) ($payload['productCode'] ?? ''));
        $unit = trim((string) ($payload['unit'] ?? ''));
        $supplierName = self::spaced($payload['supplierName'] ?? null);

        if (is_int($payload['supplierId'] ?? null)) {
            try {
                $supplier = $references->supplierByCodeOrName($payload['supplierId'], $supplierName);
            } catch (UnresolvedReference $exception) {
                $reasons[] = $exception->getMessage();
            }
        } else {
            $reasons[] = sprintf('Supplier "%s": the price names no supplier id.', $supplierName);
        }

        try {
            $product = $references->productDetail($code, $unit);
        } catch (UnresolvedReference $exception) {
            $reasons[] = sprintf('Product %s (%s): %s', $code, $unit, $exception->getMessage());
        }

        if (is_int($payload['currencyId'] ?? null)) {
            try {
                $currency = $references->currency($payload['currencyId'], self::currencyOf($payload));
            } catch (UnresolvedReference $exception) {
                $reasons[] = $exception->getMessage();
            }
        } else {
            $reasons[] = sprintf('Currency "%s": the price names no currency id.', self::currencyOf($payload));
        }

        [$branches, $branchReasons] = $this->resolveBranches($payload['branches'] ?? null, $references);
        array_push($reasons, ...$branchReasons);

        $price = $payload['price'] ?? null;

        if (! is_numeric($price)) {
            $reasons[] = 'The price has no amount.';
        }

        $expireDate = self::date($payload['expireDate'] ?? null);

        if ($expireDate === '') {
            $reasons[] = sprintf('The price has no expire date; %s needs one to create or update it.', $references->targetName());
        }

        if ($reasons !== [] || $supplier === null || $product === null || $currency === null || $branches === null || ! is_numeric($price)) {
            return SyncResolution::blocked($reasons);
        }

        usort($branches, static fn (ResolvedReference $a, ResolvedReference $b): int => $a->targetId <=> $b->targetId);

        return SyncResolution::ready([
            'supplierId' => $supplier->targetId,
            // A supplier matched by name keeps no code, so the draft is
            // keyed by name as its source is (and finds its price after a create).
            'supplierCode' => self::spaced($payload['supplierCode'] ?? null) !== '' ? $supplier->matchedOn : null,
            'supplierName' => $supplierName,
            'productDetailId' => $product->targetId,
            'productCode' => $code,
            'unit' => $unit,
            'currencyId' => $currency->targetId,
            'currencySign' => self::currencyOf($payload),
            'price' => (float) $price,
            'priceDate' => self::date($payload['priceDate'] ?? null),
            'expireDate' => $expireDate,
            'branchIds' => array_map(static fn (ResolvedReference $branch): int => $branch->targetId, $branches),
            'branchNames' => array_map(static fn (ResolvedReference $branch): string => (string) $branch->targetLabel, $branches),
        ]);
    }

    public function findOnTarget(EsbConnectionScope $target, array $payload): array
    {
        return $this->targetIndex($target)[$this->key($payload)] ?? [];
    }

    public function differences(array $draft, SyncMasterTargetRecord $target): array
    {
        $differences = [];

        $source = self::amountText($draft['price'] ?? null);
        $current = self::amountText($target->payload['price'] ?? null);

        if ($source !== $current) {
            $differences[] = new SyncFieldDifference('price', 'Price', $current, $source);
        }

        $source = self::date($draft['expireDate'] ?? null);
        $current = self::date($target->payload['expireDate'] ?? null);

        if ($source !== $current) {
            $differences[] = new SyncFieldDifference('expireDate', 'Expire date', $current, $source);
        }

        /** @var list<int> $sourceIds */
        $sourceIds = $draft['branchIds'] ?? [];
        $scope = is_array($target->payload['branches'] ?? null) ? $target->payload['branches'] : [];
        $targetIds = ($scope['all'] ?? null) === true ? [] : array_map('intval', $scope['ids'] ?? []);
        sort($targetIds);

        if ($sourceIds !== $targetIds || ($scope['all'] ?? null) === null) {
            $differences[] = new SyncFieldDifference(
                'branches',
                'Branches',
                self::branchText($scope['all'] ?? null, $scope['names'] ?? []),
                self::branchText($sourceIds === [], $draft['branchNames'] ?? []),
            );
        }

        return $differences;
    }

    public function create(EsbConnectionScope $target, array $draft): ?int
    {
        unset($this->targetByKey[$target->name()]);

        $prices = $target->make(PricelistSource::class);

        try {
            $waitingBefore = $this->waitingProposals($prices);
        } catch (EsbException $exception) {
            throw new SyncMasterNotWritten(sprintf(
                'Could not read the pricelist proposals waiting for approval in %s, which the sync needs to find the one it creates: %s Nothing was sent.',
                $target->name(),
                $exception->safeMessage(),
            ));
        }

        $prices->createPricelist($this->draftOf($draft));

        $number = $this->newProposal($target, $prices, $waitingBefore, $draft);

        try {
            $prices->decideTempPricelist($number, ApprovalDecision::Authorize);
        } catch (EsbException $exception) {
            throw new SyncMasterWriteUnconfirmed(sprintf(
                '%s created pricelist proposal %s, but %s: %s The proposal is kept. Authorize it in %s, then compare again.',
                $target->name(),
                $number,
                $exception->mayHaveBeenApplied() ? 'gave no clear answer to authorizing it ('.$exception->kind().')' : 'refused to authorize it',
                self::reason($exception),
                $target->name(),
            ));
        }

        unset($this->targetByKey[$target->name()]);

        try {
            $matches = $this->findOnTarget($target, $draft);
        } catch (EsbException) {
            // Created and authorized; only finding the id failed. The send is
            // left unconfirmed for the operator, not marked failed.
            return null;
        }

        return count($matches) === 1 ? $matches[0]->id : null;
    }

    public function update(EsbConnectionScope $target, int $targetId, array $draft): void
    {
        unset($this->targetByKey[$target->name()]);

        $prices = $target->make(PricelistSource::class);

        try {
            $current = $prices->findPrice($targetId);
        } catch (EsbException $exception) {
            throw new SyncMasterNotWritten(sprintf(
                'Could not open price id %d in %s to check it before the update: %s Nothing was sent.',
                $targetId,
                $target->name(),
                $exception->safeMessage(),
            ));
        }

        if ($current === null
            || $current->productDetailId !== (int) $draft['productDetailId']
            || $current->supplierId !== (int) $draft['supplierId']
            || ($current->currencyId !== null && $current->currencyId !== (int) $draft['currencyId'])) {
            throw new SyncMasterNotWritten(sprintf(
                'Price id %d in %s opens %s, not this price. Nothing was sent. Update it in %s itself, and tell the gateway team: the list id and the price id differ (open question 2.4).',
                $targetId,
                $target->name(),
                $current === null ? 'nothing' : sprintf('%s %s (%s) of %s', $current->productCode, $current->productName, $current->unit, $current->supplierName),
                $target->name(),
            ));
        }

        $prices->updatePrice($targetId, $this->draftOf($draft));
    }

    /**
     * The target's waiting proposals, by number.
     *
     * @return list<string>
     *
     * @throws EsbException
     */
    private function waitingProposals(PricelistSource $prices): array
    {
        $numbers = [];
        $page = 1;

        do {
            $result = $prices->listTempPricelists(new TempPricelistQuery(page: $page, limit: self::PAGE_SIZE, statusId: self::WAITING_FOR_APPROVAL));

            foreach ($result->pricelists as $proposal) {
                $numbers[] = $proposal->number;
            }

            $page++;
        } while (($result->pagination?->hasMorePages() ?? false) && $result->pricelists !== [] && $page <= self::MAX_PROPOSAL_PAGES);

        return $numbers;
    }

    /**
     * The number of the one proposal the create added: new since $before,
     * and holding exactly this price.
     *
     * @param  list<string>  $before
     * @param  array<string, mixed>  $draft
     *
     * @throws SyncMasterWriteUnconfirmed
     */
    private function newProposal(EsbConnectionScope $target, PricelistSource $prices, array $before, array $draft): string
    {
        $matches = [];

        try {
            foreach (array_diff($this->waitingProposals($prices), $before) as $number) {
                $proposal = $prices->findTempPricelist($number);

                if ($proposal !== null && self::proposes($proposal, $draft)) {
                    $matches[] = $number;
                }
            }
        } catch (EsbException $exception) {
            throw new SyncMasterWriteUnconfirmed(sprintf(
                '%s accepted the pricelist proposal, but the gateway could not read the proposals waiting for approval to authorize it: %s Find it in %s, authorize it there, then compare again.',
                $target->name(),
                $exception->safeMessage(),
                $target->name(),
            ));
        }

        if (count($matches) !== 1) {
            throw new SyncMasterWriteUnconfirmed(sprintf(
                '%s accepted the pricelist proposal, but %s among the proposals waiting for approval, so nothing was authorized. Check them in %s, authorize the right one there, then compare again.',
                $target->name(),
                $matches === [] ? 'no new proposal for this price shows up' : sprintf('%d new proposals hold this price (%s)', count($matches), implode(', ', $matches)),
                $target->name(),
            ));
        }

        return $matches[0];
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private static function proposes(TempPricelist $proposal, array $draft): bool
    {
        $line = $proposal->lines[0] ?? null;

        return count($proposal->lines) === 1
            && $line !== null
            && $line->productDetailId === (int) $draft['productDetailId']
            && self::amountText($line->price) === self::amountText($draft['price'])
            && $proposal->supplierId === (int) $draft['supplierId']
            && $proposal->currencyId === (int) $draft['currencyId']
            && self::date($proposal->priceDate) === self::date($draft['priceDate'])
            && self::date($proposal->expireDate) === self::date($draft['expireDate']);
    }

    /**
     * @return array{0: list<ResolvedReference>|null, 1: list<string>}
     *
     * @throws EsbException
     */
    private function resolveBranches(mixed $scope, ReferenceResolver $references): array
    {
        $scope = is_array($scope) ? $scope : [];
        $all = $scope['all'] ?? null;

        if ($all === true) {
            return [[], []];
        }

        /** @var list<int> $ids */
        $ids = $scope['ids'] ?? [];
        /** @var list<string> $names */
        $names = $scope['names'] ?? [];

        if ($all !== false || $ids === []) {
            return [null, ['The branches the price applies to are not known, so they cannot be matched.']];
        }

        $branches = [];
        $reasons = [];

        foreach ($ids as $index => $id) {
            try {
                $branches[] = $references->branch($id, $names[$index] ?? null);
            } catch (UnresolvedReference $exception) {
                $reasons[] = $exception->getMessage();
            }
        }

        return [$reasons === [] ? $branches : null, $reasons];
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private function draftOf(array $draft): PricelistDraft
    {
        return new PricelistDraft(
            supplierId: (int) $draft['supplierId'],
            currencyId: (int) $draft['currencyId'],
            priceDate: (string) $draft['priceDate'],
            expireDate: (string) $draft['expireDate'],
            branchIds: array_values(array_map('intval', $draft['branchIds'] ?? [])),
            lines: [new PricelistDraftLine((int) $draft['productDetailId'], (float) $draft['price'])],
        );
    }

    /**
     * @return array<string, list<SyncMasterTargetRecord>>
     *
     * @throws EsbException
     */
    private function targetIndex(EsbConnectionScope $target): array
    {
        if (isset($this->targetByKey[$target->name()])) {
            return $this->targetByKey[$target->name()];
        }

        $prices = $target->make(PricelistSource::class);
        $index = [];
        $page = 1;

        do {
            $result = $prices->listPrices(new PricelistQuery(page: $page, limit: self::PAGE_SIZE));

            foreach ($result->entries as $entry) {
                if ($entry->rowId === null) {
                    continue;
                }

                $payload = $this->payloadOf($target, $entry);
                $key = $this->key($payload);

                $record = new SyncMasterTargetRecord($entry->rowId, $this->label($payload), $payload, []);

                if ($key !== '') {
                    $index[$key][] = $record;
                }

                // Also under its supplier's name, for a source supplier with
                // no code (ADR-038).
                $byName = $this->keyFor(self::nameKey($payload), $payload);

                if ($byName !== '' && $byName !== $key) {
                    $index[$byName][] = $record;
                }
            }

            $page++;
        } while (($result->pagination?->hasMorePages() ?? false) && $result->entries !== [] && $page <= self::MAX_TARGET_PAGES);

        return $this->targetByKey[$target->name()] = $index;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws EsbException
     */
    private function payloadOf(EsbConnectionScope $scope, PricelistEntry $entry): array
    {
        return [
            'id' => $entry->rowId,
            'supplierId' => $entry->supplierId,
            'supplierCode' => $entry->supplierId !== null ? ($this->codesOf($scope, LookupKind::Suppliers)[$entry->supplierId] ?? null) : null,
            'supplierName' => $entry->supplierName,
            'productCode' => $entry->productCode,
            'productName' => $entry->productName,
            'unit' => $entry->unit,
            'currencyId' => $entry->currencyId,
            'currencySign' => $entry->currencyId !== null ? ($this->codesOf($scope, LookupKind::Currencies)[$entry->currencyId] ?? null) : null,
            'currencyName' => $entry->currencyName,
            'price' => $entry->price,
            'priceDate' => $entry->priceDate,
            'expireDate' => $entry->expireDate,
            'branches' => [
                'all' => $entry->branches->all,
                'ids' => $entry->branches->ids,
                'names' => $entry->branches->names,
            ],
        ];
    }

    /**
     * A whole lookup list of one connection as id => code (supplier code,
     * currency sign), read once per run.
     *
     * @return array<int, string>
     *
     * @throws EsbException
     */
    private function codesOf(EsbConnectionScope $scope, LookupKind $kind): array
    {
        $cacheKey = $scope->name().':'.$kind->value;

        if (isset($this->codes[$cacheKey])) {
            return $this->codes[$cacheKey];
        }

        $codes = [];

        foreach ($scope->make(LookupSource::class)->lookup($kind, new LookupQuery(limit: self::WHOLE_LIST_LIMIT))->options as $option) {
            $code = trim((string) $option->code);

            if (is_numeric($option->value) && $code !== '') {
                $codes[(int) $option->value] = $code;
            }
        }

        return $this->codes[$cacheKey] = $codes;
    }

    /**
     * The ESB's own per-field messages where it gave any; otherwise the safe
     * summary.
     */
    private static function reason(EsbException $exception): string
    {
        if ($exception->fieldErrors === []) {
            return $exception->safeMessage();
        }

        return implode('; ', array_map(
            static fn (EsbFieldError $error): string => $error->message,
            $exception->fieldErrors,
        )).'.';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function currencyOf(array $payload): string
    {
        $sign = trim((string) ($payload['currencySign'] ?? ''));

        return $sign !== '' ? $sign : trim((string) ($payload['currencyName'] ?? ''));
    }

    /**
     * @param  list<string>  $names
     */
    private static function branchText(?bool $all, array $names): string
    {
        return match (true) {
            $all === true => 'All branches',
            $names === [] => 'Unknown',
            default => implode(', ', $names),
        };
    }

    private static function spaced(mixed $value): string
    {
        return (string) preg_replace('/\s+/u', ' ', trim((string) $value));
    }

    /** Units compare ignoring case and every space, as ReferenceResolver::productDetail() does. */
    private static function unitKey(mixed $value): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', (string) $value));
    }

    /** The YYYY-MM-DD part of a date, or '' for none. */
    private static function date(mixed $value): string
    {
        return substr(trim((string) $value), 0, 10);
    }

    /** An amount as text without trailing zeros, so 12000 and 12000.00 are one; '' for none. */
    private static function amountText(mixed $value): string
    {
        if (! is_numeric($value)) {
            return '';
        }

        return rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');
    }
}
