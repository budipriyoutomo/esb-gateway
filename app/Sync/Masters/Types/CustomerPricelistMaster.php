<?php

namespace App\Sync\Masters\Types;

use App\Domain\Canonical\CustomerPricelistDraft;
use App\Domain\Canonical\CustomerPricelistEntry;
use App\Domain\Canonical\CustomerPricelistQuery;
use App\Domain\Canonical\PricelistDraftLine;
use App\Integrations\Contracts\CustomerPricelistSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Sync\Masters\SyncableMaster;
use App\Sync\Masters\SyncFieldDifference;
use App\Sync\Masters\SyncMasterListItem;
use App\Sync\Masters\SyncMasterListPage;
use App\Sync\Masters\SyncMasterTargetRecord;
use App\Sync\Masters\SyncMasterType;
use App\Sync\ReferenceResolver;
use App\Sync\SyncResolution;
use App\Sync\UnresolvedReference;

/**
 * Customer prices in a master sync (ADR-036, TODO-master-sync.md M4).
 *
 * The key is what both sides' lists carry: customer name, product code,
 * unit, currency and price date. The price date is part of it because the
 * ERP keeps a price per date; a later price is another row, created, not an
 * update of the earlier one. Price and expire date are what an update
 * changes.
 *
 * The source is read from its list alone (no detail per price). The draft
 * names the target's own customer (by name), product detail (by product
 * code and unit) and currency (by name or sign).
 *
 * The ERP answers a create with no id, so after a create the target's list
 * is read again for the key: exactly one row there is the new one; anything
 * else leaves the send unconfirmed.
 */
final class CustomerPricelistMaster implements SyncableMaster
{
    private const PAGE_SIZE = 100;

    /** A bound on the target read: PAGE_SIZE × this many prices. */
    private const MAX_TARGET_PAGES = 100;

    /** @var array<string, array<string, list<SyncMasterTargetRecord>>> target records by connection, then key */
    private array $targetByKey = [];

    public function type(): SyncMasterType
    {
        return SyncMasterType::CustomerPricelist;
    }

    public function listPage(EsbConnectionScope $source, int $page, int $limit): SyncMasterListPage
    {
        $result = $source->make(CustomerPricelistSource::class)->listPrices(new CustomerPricelistQuery(page: $page, limit: $limit));

        $items = [];

        foreach ($result->entries as $entry) {
            if ($entry->id === null) {
                continue;
            }

            $payload = $this->payloadOf($entry);
            $items[] = new SyncMasterListItem($entry->id, $this->label($payload), $payload);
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
        $customer = mb_strtolower(self::spaced($payload['customerName'] ?? null));
        $product = mb_strtoupper(trim((string) ($payload['productCode'] ?? '')));

        if ($customer === '' || $product === '') {
            return '';
        }

        return implode('|', [
            $customer,
            $product,
            self::unitKey($payload['unit'] ?? null),
            mb_strtoupper(trim((string) ($payload['currencyName'] ?? ''))),
            self::date($payload['priceDate'] ?? null),
        ]);
    }

    public function label(array $payload): string
    {
        return sprintf(
            '%s — %s %s (%s, %s) from %s',
            self::spaced($payload['customerName'] ?? null),
            trim((string) ($payload['productCode'] ?? '')),
            trim((string) ($payload['productName'] ?? '')),
            trim((string) ($payload['unit'] ?? '')),
            trim((string) ($payload['currencyName'] ?? '')),
            self::date($payload['priceDate'] ?? null),
        );
    }

    public function fingerprint(array $payload): array
    {
        return [
            'customerName' => $payload['customerName'] ?? null,
            'productCode' => $payload['productCode'] ?? null,
            'unit' => $payload['unit'] ?? null,
            'currencyName' => $payload['currencyName'] ?? null,
            'price' => self::amountText($payload['price'] ?? null),
            'priceDate' => $payload['priceDate'] ?? null,
            'expireDate' => $payload['expireDate'] ?? null,
        ];
    }

    public function resolve(array $payload, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $customer = $product = $currency = null;
        $code = trim((string) ($payload['productCode'] ?? ''));
        $unit = trim((string) ($payload['unit'] ?? ''));

        try {
            $customer = $references->customerNamed((string) ($payload['customerName'] ?? ''));
        } catch (UnresolvedReference $exception) {
            $reasons[] = $exception->getMessage();
        }

        try {
            $product = $references->productDetail($code, $unit);
        } catch (UnresolvedReference $exception) {
            $reasons[] = sprintf('Product %s (%s): %s', $code, $unit, $exception->getMessage());
        }

        try {
            $currency = $references->currencyNamed((string) ($payload['currencyName'] ?? ''));
        } catch (UnresolvedReference $exception) {
            $reasons[] = $exception->getMessage();
        }

        $price = $payload['price'] ?? null;

        if (! is_numeric($price)) {
            $reasons[] = 'The price has no amount.';
        }

        $expireDate = self::date($payload['expireDate'] ?? null);

        if ($expireDate === '') {
            $reasons[] = 'The price has no expire date.';
        }

        if ($reasons !== [] || $customer === null || $product === null || $currency === null || ! is_numeric($price)) {
            return SyncResolution::blocked($reasons);
        }

        return SyncResolution::ready([
            'customerId' => $customer->targetId,
            'customerName' => self::spaced($payload['customerName'] ?? null),
            'productDetailId' => $product->targetId,
            'productCode' => $code,
            'unit' => $unit,
            'currencyId' => $currency->targetId,
            'currencyName' => trim((string) ($payload['currencyName'] ?? '')),
            'price' => (float) $price,
            'priceDate' => self::date($payload['priceDate'] ?? null),
            'expireDate' => $expireDate,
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

        return $differences;
    }

    public function create(EsbConnectionScope $target, array $draft): ?int
    {
        unset($this->targetByKey[$target->name()]);

        $target->make(CustomerPricelistSource::class)->createPrices($this->draftOf($draft));

        unset($this->targetByKey[$target->name()]);

        try {
            $matches = $this->findOnTarget($target, $draft);
        } catch (EsbException) {
            // The create was confirmed; only finding its id failed. The send
            // is left unconfirmed for the operator, not marked failed.
            return null;
        }

        return count($matches) === 1 ? $matches[0]->id : null;
    }

    public function update(EsbConnectionScope $target, int $targetId, array $draft): void
    {
        unset($this->targetByKey[$target->name()]);

        $target->make(CustomerPricelistSource::class)->updatePrice($targetId, $this->draftOf($draft));
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private function draftOf(array $draft): CustomerPricelistDraft
    {
        return new CustomerPricelistDraft(
            customerId: (int) $draft['customerId'],
            currencyId: (int) $draft['currencyId'],
            priceDate: (string) $draft['priceDate'],
            expireDate: (string) $draft['expireDate'],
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

        $prices = $target->make(CustomerPricelistSource::class);
        $index = [];
        $page = 1;

        do {
            $result = $prices->listPrices(new CustomerPricelistQuery(page: $page, limit: self::PAGE_SIZE));

            foreach ($result->entries as $entry) {
                if ($entry->id === null) {
                    continue;
                }

                $payload = $this->payloadOf($entry);
                $key = $this->key($payload);

                if ($key !== '') {
                    $index[$key][] = new SyncMasterTargetRecord($entry->id, $this->label($payload), $payload, []);
                }
            }

            $page++;
        } while (($result->pagination?->hasMorePages() ?? false) && $result->entries !== [] && $page <= self::MAX_TARGET_PAGES);

        return $this->targetByKey[$target->name()] = $index;
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadOf(CustomerPricelistEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'customerName' => $entry->customerName,
            'productCode' => $entry->productCode,
            'productName' => $entry->productName,
            'unit' => $entry->unit,
            'currencyName' => $entry->currencyName,
            'price' => $entry->price,
            'priceDate' => $entry->priceDate,
            'expireDate' => $entry->expireDate,
        ];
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
