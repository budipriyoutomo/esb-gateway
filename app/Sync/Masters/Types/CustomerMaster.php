<?php

namespace App\Sync\Masters\Types;

use App\Domain\Canonical\Customer;
use App\Domain\Canonical\CustomerBankAccount;
use App\Domain\Canonical\CustomerBranch;
use App\Domain\Canonical\CustomerContact;
use App\Domain\Canonical\CustomerDraft;
use App\Domain\Canonical\CustomerQuery;
use App\Domain\Canonical\CustomerTaxAddress;
use App\Integrations\Contracts\CustomerSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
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
 * Customers in a master sync (ADR-036, TODO-master-sync.md M4).
 *
 * The key is the customer code, without case; a customer without a code is
 * keyed by its name. The source's detail is read for every customer: the
 * list holds no contacts, branches or bank accounts.
 *
 * The draft names the target's category (matched by name) and sales
 * representative (by code); the receivable account must be an active account
 * on the target, with the same number. A contact's greeting id is copied as
 * it is: the ERP lists no greetings (open-questions 2.8), and the ids are
 * assumed the same in every company.
 *
 * The ERP's update replaces the contacts, branches and bank accounts, and the
 * sync never deletes on the target. So an update sends the source's rows,
 * each with the id of the target row it matches (contacts and branches by
 * name, bank accounts by account number), then every row only the target
 * has, unchanged -- except that it is no longer the default contact when the
 * source names one. The comparison compares exactly that.
 */
final class CustomerMaster implements SyncableMaster
{
    private const PAGE_SIZE = 100;

    /** A bound on the target read: PAGE_SIZE × this many customers. */
    private const MAX_TARGET_PAGES = 100;

    /** Draft field => how a difference names it. Rows come after these. */
    private const FIELDS = [
        'name' => 'Name',
        'code' => 'Code',
        'categoryId' => 'Category (id)',
        'paymentId' => 'Payment (1 cash, 2 credit)',
        'paymentDueDays' => 'Payment due (days)',
        'salesRepId' => 'Sales representative (id)',
        'receivableCoaNo' => 'Receivable account',
        'vatSubject' => 'Subject to VAT',
        'lockVat' => 'VAT locked',
        'npwp' => 'NPWP',
        'taxName' => 'Tax name',
        'address' => 'Address',
        'block' => 'Block',
        'number' => 'Number',
        'rt' => 'RT',
        'rw' => 'RW',
        'subDistrict' => 'Sub-district',
        'district' => 'District',
        'city' => 'City',
        'state' => 'Province',
        'country' => 'Country',
        'zipCode' => 'Zip code',
        'phone1' => 'Phone',
        'phone2' => 'Phone 2',
        'fax' => 'Fax',
        'notes' => 'Notes',
        'taxAddress' => 'Tax address',
    ];

    /** @var array<string, array<string, list<int>>> target customer ids by connection, then key */
    private array $targetIds = [];

    /** @var array<string, array<int, Customer|null>> target customers by connection, then id */
    private array $targetCustomers = [];

    public function type(): SyncMasterType
    {
        return SyncMasterType::Customer;
    }

    public function listPage(EsbConnectionScope $source, int $page, int $limit): SyncMasterListPage
    {
        $result = $source->make(CustomerSource::class)->listCustomers(new CustomerQuery(page: $page, limit: $limit));

        $items = [];

        foreach ($result->customers as $customer) {
            if ($customer->id !== null) {
                $items[] = new SyncMasterListItem($customer->id, $customer->name);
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
        $customer = $source->make(CustomerSource::class)->findCustomer($item->sourceId);

        return $customer === null ? ['id' => $item->sourceId, 'name' => $item->label] : self::payloadOf($customer);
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
        $fingerprint = $payload;
        unset($fingerprint['id']);

        foreach (['pics', 'branches', 'banks'] as $rows) {
            $fingerprint[$rows] = array_map(static fn (array $row): array => array_diff_key($row, ['id' => true]), self::rows($payload[$rows] ?? null));
        }

        return $fingerprint;
    }

    public function resolve(array $payload, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $draft = $payload;
        unset($draft['id'], $draft['active']);

        if (is_numeric($payload['categoryId'] ?? null)) {
            try {
                $draft['categoryId'] = $references->customerCategory((int) $payload['categoryId'])->targetId;
            } catch (UnresolvedReference $exception) {
                $reasons[] = $exception->getMessage();
            }
        }

        if (is_numeric($payload['salesRepId'] ?? null)) {
            try {
                $draft['salesRepId'] = $references->salesRepresentative((int) $payload['salesRepId'])->targetId;
            } catch (UnresolvedReference $exception) {
                $reasons[] = $exception->getMessage();
            }
        }

        $coaNo = trim((string) ($payload['receivableCoaNo'] ?? ''));

        if ($coaNo !== '') {
            try {
                $references->account($coaNo);
            } catch (UnresolvedReference $exception) {
                $reasons[] = 'Receivable account: '.$exception->getMessage();
            }
        }

        $pics = self::rows($payload['pics'] ?? null);

        if ($pics === []) {
            $reasons[] = 'The customer has no contact; the ERP needs at least one.';
        }

        foreach ($pics as $pic) {
            $name = trim((string) ($pic['name'] ?? ''));

            if (! is_numeric($pic['greetingId'] ?? null)) {
                $reasons[] = sprintf('Contact "%s" has no greeting.', $name);
            }

            if (! self::acceptedEmail($pic['email'] ?? null)) {
                $reasons[] = sprintf(
                    'Contact "%s": email "%s" is not an address the ERP accepts. Correct it in %s, then pull again.',
                    $name,
                    (string) $pic['email'],
                    $references->sourceName(),
                );
            }
        }

        if ($reasons !== []) {
            return SyncResolution::blocked($reasons);
        }

        foreach (['pics', 'branches', 'banks'] as $rows) {
            $draft[$rows] = array_map(static fn (array $row): array => ['id' => null, ...array_diff_key($row, ['id' => true])], self::rows($payload[$rows] ?? null));
        }

        return SyncResolution::ready($draft);
    }

    public function findOnTarget(EsbConnectionScope $target, array $payload): array
    {
        $records = [];

        foreach ($this->targetIndex($target)[$this->key($payload)] ?? [] as $id) {
            $customer = $this->targetCustomer($target, $id);

            if ($customer === null) {
                continue;
            }

            $notes = $customer->active === false
                ? [sprintf('%s is inactive in %s. The sync does not restore it.', $customer->name, $target->name())]
                : [];

            $records[] = new SyncMasterTargetRecord($customer->id, $customer->name, self::payloadOf($customer), $notes);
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

        foreach (['pics' => 'Contacts', 'branches' => 'Branches', 'banks' => 'Bank accounts'] as $rows => $label) {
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

        return $target->make(CustomerSource::class)->createCustomer(self::draftOf($draft));
    }

    public function update(EsbConnectionScope $target, int $targetId, array $draft): void
    {
        try {
            $current = $this->targetCustomer($target, $targetId);
        } catch (EsbException $exception) {
            throw new EsbConfigurationException(sprintf('%s could not be read before the update, so nothing was sent: %s', $target->name(), $exception->safeMessage()));
        }

        if ($current === null) {
            throw new EsbConfigurationException(sprintf('%s no longer has customer %d, so nothing was sent.', $target->name(), $targetId));
        }

        $merged = self::merged($draft, self::payloadOf($current));

        // A row only the target has is sent back as it is, and the ERP
        // validates it again: refuse here, before anything is sent.
        foreach (self::rows($merged['pics'] ?? null) as $pic) {
            if (! self::acceptedEmail($pic['email'] ?? null)) {
                throw new EsbConfigurationException(sprintf(
                    'Contact "%s" in %s has email "%s", which the ERP refuses, and an update sends every contact back. Nothing was sent. Correct it in %s, then compare again.',
                    trim((string) ($pic['name'] ?? '')),
                    $target->name(),
                    (string) $pic['email'],
                    $target->name(),
                ));
            }
        }

        unset($this->targetIds[$target->name()], $this->targetCustomers[$target->name()][$targetId]);

        $target->make(CustomerSource::class)->updateCustomer($targetId, self::draftOf($merged));
    }

    /**
     * The draft as an update would send it over the target's customer: the
     * source's rows with the matching target rows' ids, then the rows only
     * the target has.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    private static function merged(array $draft, array $target): array
    {
        $sourceHasDefault = array_filter(self::rows($draft['pics'] ?? null), static fn (array $pic): bool => (bool) ($pic['isDefault'] ?? false)) !== [];

        $draft['pics'] = self::mergeRows(
            self::rows($draft['pics'] ?? null),
            self::rows($target['pics'] ?? null),
            static fn (array $pic): string => self::normalisedName($pic['name'] ?? null),
            static fn (array $pic): array => $sourceHasDefault ? [...$pic, 'isDefault' => false] : $pic,
        );
        $draft['branches'] = self::mergeRows(
            self::rows($draft['branches'] ?? null),
            self::rows($target['branches'] ?? null),
            static fn (array $branch): string => self::normalisedName($branch['name'] ?? null),
        );
        $draft['banks'] = self::mergeRows(
            self::rows($draft['banks'] ?? null),
            self::rows($target['banks'] ?? null),
            static fn (array $bank): string => trim((string) ($bank['accountNumber'] ?? '')) !== ''
                ? 'no:'.preg_replace('/[\s.-]+/', '', (string) $bank['accountNumber'])
                : 'name:'.self::normalisedName(($bank['bankName'] ?? '').' '.($bank['accountName'] ?? '')),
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
    private static function mergeRows(array $source, array $target, callable $keyOf, ?callable $keep = null): array
    {
        $unmatched = $target;
        $merged = [];

        foreach ($source as $row) {
            $row['id'] = null;

            foreach ($unmatched as $index => $candidate) {
                if ($keyOf($candidate) === $keyOf($row)) {
                    $row['id'] = $candidate['id'] ?? null;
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
     * @return array<string, list<int>> customer ids by key
     *
     * @throws EsbException
     */
    private function targetIndex(EsbConnectionScope $target): array
    {
        if (isset($this->targetIds[$target->name()])) {
            return $this->targetIds[$target->name()];
        }

        $customers = $target->make(CustomerSource::class);
        $index = [];
        $page = 1;

        do {
            $result = $customers->listCustomers(new CustomerQuery(page: $page, limit: self::PAGE_SIZE));

            foreach ($result->customers as $customer) {
                if ($customer->id === null) {
                    continue;
                }

                if (trim((string) $customer->code) !== '') {
                    $index['code:'.mb_strtoupper(trim((string) $customer->code))][] = $customer->id;
                }

                $name = self::normalisedName($customer->name);

                if ($name !== '') {
                    $index['name:'.$name][] = $customer->id;
                }
            }

            $page++;
        } while (($result->pagination?->hasMorePages() ?? false) && $result->customers !== [] && $page <= self::MAX_TARGET_PAGES);

        return $this->targetIds[$target->name()] = $index;
    }

    /**
     * @throws EsbException
     */
    private function targetCustomer(EsbConnectionScope $target, int $id): ?Customer
    {
        if (! array_key_exists($id, $this->targetCustomers[$target->name()] ?? [])) {
            $this->targetCustomers[$target->name()][$id] = $target->make(CustomerSource::class)->findCustomer($id);
        }

        return $this->targetCustomers[$target->name()][$id];
    }

    /**
     * @return array<string, mixed>
     */
    private static function payloadOf(Customer $customer): array
    {
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode($customer), true);
        unset($payload['provider'], $payload['createdBy'], $payload['createdAt'], $payload['editedBy'], $payload['editedAt']);

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private static function draftOf(array $draft): CustomerDraft
    {
        $string = static fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? $value : null;
        $int = static fn (mixed $value): ?int => is_numeric($value) && (int) $value > 0 ? (int) $value : null;
        $tax = is_array($draft['taxAddress'] ?? null) ? $draft['taxAddress'] : [];

        $fields = [
            'name' => (string) ($draft['name'] ?? ''),
            'code' => $string($draft['code'] ?? null),
            'categoryId' => $int($draft['categoryId'] ?? null),
            'paymentId' => $int($draft['paymentId'] ?? null) ?? 1,
            'paymentDueDays' => $int($draft['paymentDueDays'] ?? null),
            'salesRepId' => $int($draft['salesRepId'] ?? null),
            'receivableCoaNo' => $string($draft['receivableCoaNo'] ?? null),
            'vatSubject' => (bool) ($draft['vatSubject'] ?? false),
            'lockVat' => (bool) ($draft['lockVat'] ?? false),
            'npwp' => $string($draft['npwp'] ?? null),
            'taxName' => $string($draft['taxName'] ?? null),
        ];

        foreach (['address', 'block', 'number', 'rt', 'rw', 'subDistrict', 'district', 'city', 'state', 'country', 'zipCode', 'phone1', 'phone2', 'fax', 'notes'] as $field) {
            $fields[$field] = $string($draft[$field] ?? null);
        }

        $taxFields = ['referMain' => (bool) ($tax['referMain'] ?? true)];

        foreach (['address', 'block', 'number', 'rt', 'rw', 'subDistrict', 'district', 'city', 'state', 'country', 'zipCode', 'phone'] as $field) {
            $taxFields[$field] = $string($tax[$field] ?? null);
        }

        return new CustomerDraft(...[
            ...$fields,
            'taxAddress' => new CustomerTaxAddress(...$taxFields),
            'pics' => array_map(static fn (array $pic): CustomerContact => new CustomerContact(
                id: $int($pic['id'] ?? null),
                greetingId: $int($pic['greetingId'] ?? null),
                name: (string) ($pic['name'] ?? ''),
                cellPhone: $string($pic['cellPhone'] ?? null),
                email: $string($pic['email'] ?? null),
                isDefault: (bool) ($pic['isDefault'] ?? false),
                sendSoEmail: (bool) ($pic['sendSoEmail'] ?? false),
                active: (bool) ($pic['active'] ?? true),
            ), self::rows($draft['pics'] ?? null)),
            'branches' => array_map(static fn (array $branch): CustomerBranch => new CustomerBranch(
                id: $int($branch['id'] ?? null),
                name: (string) ($branch['name'] ?? ''),
                active: (bool) ($branch['active'] ?? true),
            ), self::rows($draft['branches'] ?? null)),
            'banks' => array_map(static fn (array $bank): CustomerBankAccount => new CustomerBankAccount(
                id: $int($bank['id'] ?? null),
                bankName: $string($bank['bankName'] ?? null),
                accountName: $string($bank['accountName'] ?? null),
                accountNumber: $string($bank['accountNumber'] ?? null),
                active: (bool) ($bank['active'] ?? true),
            ), self::rows($draft['banks'] ?? null)),
        ]);
    }

    /**
     * A value as a difference shows it: '' for none, Yes/No for flags, a
     * tax address as one line.
     */
    private static function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_array($value)) {
            if (($value['referMain'] ?? true) === true) {
                return 'Same as the address';
            }

            unset($value['referMain']);

            return implode(', ', array_filter(array_map(static fn (mixed $part): string => trim((string) $part), $value)));
        }

        return trim((string) $value);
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
                'pics' => [
                    'greeting '.($row['greetingId'] ?? '?'),
                    trim((string) ($row['name'] ?? '')),
                    $row['cellPhone'] ?? null,
                    $row['email'] ?? null,
                    $flag('isDefault', 'default'),
                    $flag('sendSoEmail', 'SO email'),
                    ($row['active'] ?? true) ? null : 'inactive',
                ],
                'branches' => [trim((string) ($row['name'] ?? '')), ($row['active'] ?? true) ? null : 'inactive'],
                default => [
                    $row['bankName'] ?? null,
                    $row['accountName'] ?? null,
                    $row['accountNumber'] ?? null,
                    ($row['active'] ?? true) ? null : 'inactive',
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

    /**
     * No email, or one the ERP's check accepts: its validator refuses what
     * FILTER_VALIDATE_EMAIL refuses (no domain dot, spaces, several addresses).
     */
    private static function acceptedEmail(mixed $email): bool
    {
        if ($email === null || (is_string($email) && trim($email) === '')) {
            return true;
        }

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    private static function normalisedName(mixed $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $name)));
    }
}
