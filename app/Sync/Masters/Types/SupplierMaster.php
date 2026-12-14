<?php

namespace App\Sync\Masters\Types;

use App\Domain\Canonical\Supplier;
use App\Domain\Canonical\SupplierBankAccount;
use App\Domain\Canonical\SupplierContact;
use App\Domain\Canonical\SupplierDraft;
use App\Domain\Canonical\SupplierProduct;
use App\Domain\Canonical\SupplierQuery;
use App\Integrations\Contracts\SupplierSource;
use App\Integrations\ESB\ContactEmail;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Sync\Masters\SyncableMaster;
use App\Sync\Masters\SyncFieldDifference;
use App\Sync\Masters\SyncMasterListItem;
use App\Sync\Masters\SyncMasterListPage;
use App\Sync\Masters\SyncMasterNotWritten;
use App\Sync\Masters\SyncMasterTargetRecord;
use App\Sync\Masters\SyncMasterType;
use App\Sync\ReferenceResolver;
use App\Sync\SyncResolution;
use App\Sync\UnresolvedReference;

/**
 * Suppliers in a master sync (ADR-036, TODO-master-sync.md M4, [ESB-076]).
 *
 * The key is the supplier code, without case; a supplier without a code is
 * keyed by its name. The source's detail is read for every supplier.
 *
 * The draft names the target's category (by name: categories have no code)
 * and the target's product detail for each supplier product code (the source
 * row names only its product detail id and product name, so the source's
 * product code is looked up first, then matched by code and unit). The
 * payable and advance purchase accounts must be active accounts on the
 * target with the same numbers.
 *
 * Owner decisions (2026-12-09):
 * - a contact's greeting id is copied as it is (the ERP lists no greetings;
 *   assumed the same in every company), as for customers;
 * - the payment (2026-12-14): a create copies the source's when it is 1
 *   (cash) or 2 (credit), the ids every ESB Core company shares; anything
 *   else blocks the record, since db_prod refuses a supplier without one
 *   ("PaymentID data is not found"). An update sends the target's own, so it
 *   never changes;
 * - an update sends every row: the source's, each with the id of the target
 *   row it matches (contacts by name, bank accounts by number, supplier
 *   product codes by the target product detail), then every row only the
 *   target has. Nothing is left out, so what the ERP does with an omitted
 *   row (open-questions 2.8) does not matter. A bank account's `bankID` is
 *   assumed to be the row's id (check on staging).
 */
final class SupplierMaster implements SyncableMaster
{
    private const PAGE_SIZE = 100;

    /** The payments a create copies: 1 cash, 2 credit, the same ids in every company. */
    private const PAYMENTS = [1, 2];

    /** A bound on the target read: PAGE_SIZE × this many suppliers. */
    private const MAX_TARGET_PAGES = 100;

    /** Draft field => how a difference names it. Rows come after these. */
    private const FIELDS = [
        'name' => 'Name',
        'code' => 'Code',
        'categoryId' => 'Category (id)',
        'address' => 'Address',
        'city' => 'City',
        'state' => 'Province',
        'country' => 'Country',
        'zipCode' => 'Zip code',
        'phone1' => 'Phone',
        'phone2' => 'Phone 2',
        'fax' => 'Fax',
        'npwp' => 'NPWP',
        'notes' => 'Notes',
        'creditDays' => 'Credit terms (days)',
        'payableCoaNo' => 'Payable account',
        'advancePurchaseCoaNo' => 'Advance purchase account',
        'vatSubject' => 'Subject to VAT',
        'lockVat' => 'VAT locked',
        'invoiceOnReceipt' => 'Invoice on receipt',
    ];

    private const ROWS = [
        'contacts' => 'Contacts',
        'bankAccounts' => 'Bank accounts',
        'products' => 'Supplier product codes',
    ];

    /** @var array<string, array<string, list<int>>> target supplier ids by connection, then key */
    private array $targetIds = [];

    /** @var array<string, array<int, Supplier|null>> target suppliers by connection, then id */
    private array $targetSuppliers = [];

    public function type(): SyncMasterType
    {
        return SyncMasterType::Supplier;
    }

    public function listPage(EsbConnectionScope $source, int $page, int $limit): SyncMasterListPage
    {
        $result = $source->make(SupplierSource::class)->listSuppliers(new SupplierQuery(page: $page, limit: $limit));

        $items = [];

        foreach ($result->suppliers as $supplier) {
            if ($supplier->id !== null) {
                $items[] = new SyncMasterListItem($supplier->id, $supplier->name);
            }
        }

        return new SyncMasterListPage(
            $items,
            $result->pagination->count ?? count($items),
            $result->pagination?->hasMorePages() ?? false,
        );
    }

    public function fetch(EsbConnectionScope $source, SyncMasterListItem $item): array
    {
        $supplier = $source->make(SupplierSource::class)->findSupplier($item->sourceId);

        return $supplier === null ? ['id' => $item->sourceId, 'name' => $item->label] : self::payloadOf($supplier);
    }

    public function key(array $payload): string
    {
        $code = trim((string) ($payload['code'] ?? ''));

        if ($code !== '') {
            return 'code:'.mb_strtoupper($code);
        }

        $name = self::normalisedName($payload['name'] ?? null);

        return $name === '' ? '' : 'name:'.$name;
    }

    public function label(array $payload): string
    {
        $name = trim((string) ($payload['name'] ?? ''));
        $code = trim((string) ($payload['code'] ?? ''));

        return $code === '' ? $name : sprintf('%s (%s)', $name, $code);
    }

    public function fingerprint(array $payload): array
    {
        $fingerprint = array_diff_key($payload, ['id' => true]);
        $fingerprint['contacts'] = array_map(static fn (array $row): array => array_diff_key($row, ['id' => true]), self::rows($payload['contacts'] ?? null));
        $fingerprint['bankAccounts'] = array_map(static fn (array $row): array => array_diff_key($row, ['bankId' => true]), self::rows($payload['bankAccounts'] ?? null));
        $fingerprint['products'] = array_map(static fn (array $row): array => array_diff_key($row, ['rowId' => true]), self::rows($payload['products'] ?? null));

        return $fingerprint;
    }

    public function resolve(array $payload, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $draft = array_diff_key($payload, ['id' => true, 'active' => true, 'categoryName' => true]);

        $paymentId = $payload['paymentMethodId'] ?? null;

        if (! is_int($paymentId) || $paymentId <= 0) {
            $reasons[] = 'The supplier has no payment (1 cash or 2 credit); the ERP needs one.';
        } elseif (! in_array($paymentId, self::PAYMENTS, true)) {
            $reasons[] = sprintf('The supplier\'s payment id %d is not 1 (cash) or 2 (credit), so it cannot be copied.', $paymentId);
        }

        $categoryName = trim((string) ($payload['categoryName'] ?? ''));

        if ($categoryName === '') {
            $reasons[] = 'The supplier has no category; the ERP needs one.';
        } else {
            try {
                $draft['categoryId'] = $references->supplierCategoryNamed($categoryName)->targetId;
            } catch (UnresolvedReference $exception) {
                $reasons[] = $exception->getMessage();
            }
        }

        foreach (['payableCoaNo' => ['Payable account', 'payable account'], 'advancePurchaseCoaNo' => ['Advance purchase account', 'advance purchase account']] as $field => [$label, $noun]) {
            $coaNo = trim((string) ($payload[$field] ?? ''));

            if ($coaNo === '') {
                $reasons[] = sprintf('The supplier has no %s; the ERP needs one.', $noun);

                continue;
            }

            try {
                $references->account($coaNo);
            } catch (UnresolvedReference $exception) {
                $reasons[] = $label.': '.$exception->getMessage();
            }
        }

        $contacts = self::rows($payload['contacts'] ?? null);

        if ($contacts === []) {
            $reasons[] = 'The supplier has no contact; the ERP needs at least one.';
        }

        foreach ($contacts as $contact) {
            $name = trim((string) ($contact['name'] ?? ''));

            if (! is_int($contact['greetingId'] ?? null) || $contact['greetingId'] <= 0) {
                $reasons[] = sprintf('Contact "%s" has no greeting.', $name);
            }

            if (! ContactEmail::accepted($contact['email'] ?? null)) {
                $reasons[] = sprintf(
                    'Contact "%s": email "%s" is not an address the ERP accepts. Correct it in %s, then pull again.',
                    $name,
                    (string) $contact['email'],
                    $references->sourceName(),
                );
            }
        }

        $products = [];

        foreach (self::rows($payload['products'] ?? null) as $product) {
            $name = trim((string) ($product['productName'] ?? ''));
            $unit = trim((string) ($product['uomName'] ?? ''));

            try {
                $code = $references->sourceProductDetailCode((int) ($product['productDetailId'] ?? 0), $name);
                $products[] = [
                    'rowId' => null,
                    'productDetailId' => $references->productDetail($code, $unit)->targetId,
                    'productCode' => $code,
                    'uomName' => $unit,
                    'productName' => $name,
                    'supplierProductCode' => $product['supplierProductCode'] ?? null,
                ];
            } catch (UnresolvedReference $exception) {
                $reasons[] = sprintf('Product %s (%s): %s', $name, $unit, $exception->getMessage());
            }
        }

        if ($reasons !== []) {
            return SyncResolution::blocked($reasons);
        }

        $draft['contacts'] = array_map(static fn (array $row): array => [...$row, 'id' => null], $contacts);
        $draft['bankAccounts'] = array_map(static fn (array $row): array => [...$row, 'bankId' => null], self::rows($payload['bankAccounts'] ?? null));
        $draft['products'] = $products;

        return SyncResolution::ready($draft);
    }

    public function findOnTarget(EsbConnectionScope $target, array $payload): array
    {
        $records = [];

        foreach ($this->targetIndex($target)[$this->key($payload)] ?? [] as $id) {
            $supplier = $this->targetSupplier($target, $id);

            if ($supplier === null) {
                continue;
            }

            $notes = $supplier->active === false
                ? [sprintf('%s is inactive in %s. The sync does not restore it.', $supplier->name, $target->name())]
                : [];

            $records[] = new SyncMasterTargetRecord($supplier->id, $supplier->name, self::payloadOf($supplier), $notes);
        }

        return $records;
    }

    public function differences(array $draft, SyncMasterTargetRecord $target): array
    {
        $merged = self::merged($draft, $target->payload);
        $differences = [];

        foreach (self::FIELDS as $field => $label) {
            $source = self::text($merged[$field] ?? null);
            $current = self::text($target->payload[$field] ?? null);

            if ($source !== $current) {
                $differences[] = new SyncFieldDifference($field, $label, $current, $source);
            }
        }

        foreach (self::ROWS as $rows => $label) {
            $source = self::rowsText($rows, self::rows($merged[$rows] ?? null));
            $current = self::rowsText($rows, self::rows($target->payload[$rows] ?? null));

            if ($source !== $current) {
                $differences[] = new SyncFieldDifference($rows, $label, $current, $source);
            }
        }

        return $differences;
    }

    public function create(EsbConnectionScope $target, array $draft): ?int
    {
        unset($this->targetIds[$target->name()]);

        $target->make(SupplierSource::class)->createSupplier(self::draftOf($draft, (int) ($draft['paymentMethodId'] ?? 0) ?: null));

        unset($this->targetIds[$target->name()]);

        try {
            $matches = $this->findOnTarget($target, $draft);
        } catch (EsbException) {
            // The create was confirmed; only finding its id failed.
            return null;
        }

        return count($matches) === 1 ? $matches[0]->id : null;
    }

    public function update(EsbConnectionScope $target, int $targetId, array $draft): void
    {
        try {
            $current = $this->targetSupplier($target, $targetId);
        } catch (EsbException $exception) {
            throw new SyncMasterNotWritten(sprintf('%s could not be read before the update, so nothing was sent: %s', $target->name(), $exception->safeMessage()));
        }

        if ($current === null) {
            throw new SyncMasterNotWritten(sprintf('%s no longer has supplier %d, so nothing was sent.', $target->name(), $targetId));
        }

        $merged = self::merged($draft, self::payloadOf($current));

        // A contact only the target has is sent back as it is, and the ERP
        // validates it again: refuse here, before anything is sent.
        foreach (self::rows($merged['contacts'] ?? null) as $contact) {
            if (! ContactEmail::accepted($contact['email'] ?? null)) {
                throw new SyncMasterNotWritten(sprintf(
                    'Contact "%s" in %s has email "%s", which the ERP refuses, and an update sends every contact back. Nothing was sent. Correct it in %s, then compare again.',
                    trim((string) ($contact['name'] ?? '')),
                    $target->name(),
                    (string) $contact['email'],
                    $target->name(),
                ));
            }
        }

        unset($this->targetIds[$target->name()], $this->targetSuppliers[$target->name()][$targetId]);

        $target->make(SupplierSource::class)->updateSupplier($targetId, self::draftOf($merged, $current->paymentMethodId));
    }

    /**
     * The draft as an update would send it over the target's supplier: the
     * source's rows with the matching target rows' ids, then the rows only
     * the target has.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    private static function merged(array $draft, array $target): array
    {
        $sourceHasDefault = array_filter(self::rows($draft['contacts'] ?? null), static fn (array $row): bool => (bool) ($row['isDefault'] ?? false)) !== [];

        $draft['contacts'] = self::mergeRows(
            self::rows($draft['contacts'] ?? null),
            self::rows($target['contacts'] ?? null),
            'id',
            static fn (array $row): string => self::normalisedName($row['name'] ?? null),
            static fn (array $row): array => $sourceHasDefault ? [...$row, 'isDefault' => false] : $row,
        );
        $draft['bankAccounts'] = self::mergeRows(
            self::rows($draft['bankAccounts'] ?? null),
            self::rows($target['bankAccounts'] ?? null),
            'bankId',
            static fn (array $row): string => trim((string) ($row['accountNumber'] ?? '')) !== ''
                ? 'no:'.preg_replace('/[\s.-]+/', '', (string) $row['accountNumber'])
                : 'name:'.self::normalisedName(($row['bankName'] ?? '').' '.($row['accountName'] ?? '')),
        );
        $draft['products'] = self::mergeRows(
            self::rows($draft['products'] ?? null),
            self::rows($target['products'] ?? null),
            'rowId',
            static fn (array $row): string => (string) ($row['productDetailId'] ?? ''),
        );

        return $draft;
    }

    /**
     * @param  list<array<string, mixed>>  $source
     * @param  list<array<string, mixed>>  $target
     * @param  callable(array<string, mixed>): string  $keyOf
     * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $keep  how a target-only row is kept
     * @return list<array<string, mixed>>
     */
    private static function mergeRows(array $source, array $target, string $idField, callable $keyOf, ?callable $keep = null): array
    {
        $unmatched = $target;
        $merged = [];

        foreach ($source as $row) {
            $row[$idField] = null;

            foreach ($unmatched as $index => $candidate) {
                if ($keyOf($candidate) === $keyOf($row)) {
                    $row[$idField] = $candidate[$idField] ?? null;
                    unset($unmatched[$index]);

                    break;
                }
            }

            $merged[] = $row;
        }

        foreach ($unmatched as $row) {
            $merged[] = $keep === null ? $row : $keep($row);
        }

        return $merged;
    }

    /**
     * @return array<string, list<int>> supplier ids by key
     *
     * @throws EsbException
     */
    private function targetIndex(EsbConnectionScope $target): array
    {
        if (isset($this->targetIds[$target->name()])) {
            return $this->targetIds[$target->name()];
        }

        $suppliers = $target->make(SupplierSource::class);
        $index = [];
        $page = 1;

        do {
            $result = $suppliers->listSuppliers(new SupplierQuery(page: $page, limit: self::PAGE_SIZE));

            foreach ($result->suppliers as $supplier) {
                if ($supplier->id === null) {
                    continue;
                }

                $key = $this->key(['code' => $supplier->code, 'name' => $supplier->name]);

                if ($key !== '') {
                    $index[$key][] = $supplier->id;
                }

                // A source supplier without a code is keyed by its name: a
                // target supplier with a code is found by its name too.
                $name = self::normalisedName($supplier->name);

                if (trim((string) $supplier->code) !== '' && $name !== '') {
                    $index['name:'.$name][] = $supplier->id;
                }
            }

            $page++;
        } while (($result->pagination?->hasMorePages() ?? false) && $result->suppliers !== [] && $page <= self::MAX_TARGET_PAGES);

        return $this->targetIds[$target->name()] = $index;
    }

    /**
     * @throws EsbException
     */
    private function targetSupplier(EsbConnectionScope $target, int $id): ?Supplier
    {
        if (! array_key_exists($id, $this->targetSuppliers[$target->name()] ?? [])) {
            $this->targetSuppliers[$target->name()][$id] = $target->make(SupplierSource::class)->findSupplier($id);
        }

        return $this->targetSuppliers[$target->name()][$id];
    }

    /**
     * @return array<string, mixed>
     */
    private static function payloadOf(Supplier $supplier): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode($supplier), true);

        return array_diff_key($payload, array_flip([
            'provider', 'usedInTransactions', 'attachmentCount', 'createdBy', 'createdAt', 'editedBy', 'editedAt',
        ]));
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private static function draftOf(array $draft, ?int $paymentMethodId): SupplierDraft
    {
        $string = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? $value : null;
        $int = static fn (mixed $value): ?int => is_numeric($value) && (int) $value > 0 ? (int) $value : null;

        return new SupplierDraft(
            name: (string) ($draft['name'] ?? ''),
            code: $string($draft['code'] ?? null),
            categoryId: (int) ($draft['categoryId'] ?? 0),
            payableCoaNo: (string) ($draft['payableCoaNo'] ?? ''),
            advancePurchaseCoaNo: (string) ($draft['advancePurchaseCoaNo'] ?? ''),
            address: $string($draft['address'] ?? null),
            city: $string($draft['city'] ?? null),
            state: $string($draft['state'] ?? null),
            country: $string($draft['country'] ?? null),
            zipCode: $string($draft['zipCode'] ?? null),
            phone1: $string($draft['phone1'] ?? null),
            phone2: $string($draft['phone2'] ?? null),
            fax: $string($draft['fax'] ?? null),
            npwp: $string($draft['npwp'] ?? null),
            notes: $string($draft['notes'] ?? null),
            creditDays: is_numeric($draft['creditDays'] ?? null) ? (int) $draft['creditDays'] : null,
            paymentMethodId: $paymentMethodId,
            vatSubject: (bool) ($draft['vatSubject'] ?? false),
            lockVat: (bool) ($draft['lockVat'] ?? false),
            invoiceOnReceipt: (bool) ($draft['invoiceOnReceipt'] ?? false),
            contacts: array_map(static fn (array $row): SupplierContact => new SupplierContact(
                id: $int($row['id'] ?? null),
                name: (string) ($row['name'] ?? ''),
                cellPhone: $string($row['cellPhone'] ?? null),
                email: $string($row['email'] ?? null),
                isDefault: (bool) ($row['isDefault'] ?? false),
                sendsPurchaseOrderEmail: (bool) ($row['sendsPurchaseOrderEmail'] ?? false),
                greetingId: $int($row['greetingId'] ?? null),
            ), self::rows($draft['contacts'] ?? null)),
            bankAccounts: array_map(static fn (array $row): SupplierBankAccount => new SupplierBankAccount(
                bankId: $int($row['bankId'] ?? null),
                bankName: $string($row['bankName'] ?? null),
                accountName: $string($row['accountName'] ?? null),
                accountNumber: $string($row['accountNumber'] ?? null),
            ), self::rows($draft['bankAccounts'] ?? null)),
            products: array_map(static fn (array $row): SupplierProduct => new SupplierProduct(
                productDetailId: $int($row['productDetailId'] ?? null),
                productName: $string($row['productName'] ?? null),
                supplierProductCode: $string($row['supplierProductCode'] ?? null),
                uomName: $string($row['uomName'] ?? null),
                rowId: $int($row['rowId'] ?? null),
            ), self::rows($draft['products'] ?? null)),
        );
    }

    /**
     * A value as a difference shows it: '' for none, Yes/No for flags.
     */
    private static function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Rows as one line each, sorted, without ids: what is compared.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private static function rowsText(string $kind, array $rows): string
    {
        $lines = array_map(static function (array $row) use ($kind): string {
            $flag = static fn (string $key, string $word): ?string => ($row[$key] ?? false) ? $word : null;

            $parts = match ($kind) {
                'contacts' => [
                    'greeting '.($row['greetingId'] ?? '?'),
                    trim((string) ($row['name'] ?? '')),
                    $row['cellPhone'] ?? null,
                    $row['email'] ?? null,
                    $flag('isDefault', 'default'),
                    $flag('sendsPurchaseOrderEmail', 'PO email'),
                ],
                'bankAccounts' => [
                    $row['bankName'] ?? null,
                    $row['accountName'] ?? null,
                    preg_replace('/[\s.-]+/', '', (string) ($row['accountNumber'] ?? '')),
                ],
                default => [
                    'product detail #'.($row['productDetailId'] ?? '?'),
                    $row['supplierProductCode'] ?? null,
                ],
            };

            return implode(' · ', array_filter($parts, static fn (mixed $part): bool => $part !== null && $part !== ''));
        }, $rows);

        sort($lines);

        return implode('; ', $lines);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    private static function normalisedName(mixed $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $name)));
    }
}
