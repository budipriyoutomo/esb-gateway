<?php

namespace App\Integrations\ESB\Mappers;

use App\Domain\Canonical\Customer;
use App\Domain\Canonical\CustomerBankAccount;
use App\Domain\Canonical\CustomerBranch;
use App\Domain\Canonical\CustomerContact;
use App\Domain\Canonical\CustomerDraft;
use App\Domain\Canonical\CustomerSummary;
use App\Domain\Canonical\CustomerTaxAddress;
use App\Integrations\ESB\Clients\CustomerClient;
use App\Integrations\ESB\ContactEmail;
use App\Integrations\ESB\Mappers\Concerns\ReadsEsbValues;

/**
 * Maps ESB Core customers onto the canonical Customer ([ESB-074]).
 */
class CustomerMapper
{
    use ReadsEsbValues;

    /**
     * Gateway tax-address field => vendor field, in the order they are sent.
     */
    private const TAX_FIELDS = [
        'address' => 'addressTax',
        'block' => 'blockTax',
        'number' => 'numberTax',
        'rt' => 'rtTax',
        'rw' => 'rwTax',
        'subDistrict' => 'subDistrictTax',
        'district' => 'districtTax',
        'city' => 'cityTax',
        'state' => 'stateTax',
        'country' => 'countryTax',
        'zipCode' => 'zipCodeTax',
        'phone' => 'phoneTax',
    ];

    /**
     * Gateway address field => vendor field, in the order they are sent.
     */
    private const ADDRESS_FIELDS = [
        'address' => 'address',
        'block' => 'block',
        'number' => 'number',
        'rt' => 'rt',
        'rw' => 'rw',
        'subDistrict' => 'subDistrict',
        'district' => 'district',
        'city' => 'city',
        'state' => 'state',
        'country' => 'country',
        'zipCode' => 'zipCode',
        'phone1' => 'phone1',
        'phone2' => 'phone2',
        'fax' => 'fax',
        'notes' => 'notes',
    ];

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<CustomerSummary>
     */
    public function summariesFromRows(array $rows): array
    {
        return array_map(fn (array $row): CustomerSummary => $this->summaryFromRow($row), $rows);
    }

    /**
     * @param  array<mixed>  $row
     */
    public function summaryFromRow(array $row): CustomerSummary
    {
        return new CustomerSummary(
            provider: CustomerClient::PROVIDER,
            id: $this->nullableId($row['customerID'] ?? null),
            code: $this->trimmed($row['customerCode'] ?? null),
            name: $this->stringOr($row['customerName'] ?? null, ''),
            categoryName: $this->nullableString($row['customerCategoryName'] ?? null),
            address: $this->nullableString($row['address'] ?? null),
            picName: $this->nullableString($row['picName'] ?? null),
            picPhone: $this->nullableString($row['picPhone'] ?? null),
            paymentDueDays: $this->positiveIntOrNull($row['paymentDueDays'] ?? null),
            active: $this->flag($row['flagActive'] ?? null),
        );
    }

    /**
     * The detail result, or null when it carries no id.
     *
     * @param  array<mixed>  $result
     */
    public function fromDetail(array $result): ?Customer
    {
        $id = $this->nullableId($result['customerID'] ?? null);

        if ($id === null) {
            return null;
        }

        $fields = [
            'provider' => CustomerClient::PROVIDER,
            'id' => $id,
            'name' => $this->stringOr($result['customerName'] ?? null, ''),
            'code' => $this->trimmed($result['customerCode'] ?? null),
            'categoryId' => $this->nullableId($result['customerCategoryID'] ?? null),
            'paymentId' => $this->nullableId($result['paymentID'] ?? null) ?? 1,
            'paymentDueDays' => $this->positiveIntOrNull($result['paymentDueDays'] ?? null),
            'salesRepId' => $this->nullableId($result['salesRepID'] ?? null),
            'receivableCoaNo' => $this->trimmed($result['receivableCoaNo'] ?? null),
            'vatSubject' => $this->flag($result['vatSubject'] ?? null) ?? false,
            'lockVat' => $this->flag($result['lockVAT'] ?? $result['lockVat'] ?? null) ?? false,
            'npwp' => $this->nullableString($result['npwp'] ?? $result['NPWP'] ?? null),
            'taxName' => $this->nullableString($result['customerTaxName'] ?? null),
        ];

        foreach (self::ADDRESS_FIELDS as $field => $vendor) {
            $fields[$field] = $this->nullableString($result[$vendor] ?? null);
        }

        return new Customer(...[
            ...$fields,
            'taxAddress' => $this->taxAddressFrom($result['customerTax'] ?? null),
            'pics' => $this->contactsFrom($result['customerPic'] ?? null),
            'branches' => $this->branchesFrom($result['customerBranch'] ?? null),
            'banks' => $this->banksFrom($result['customerBank'] ?? null),
            'active' => $this->flag($result['flagActive'] ?? null),
            'createdBy' => $this->nullableString($result['createdBy'] ?? null),
            'createdAt' => $this->nullableString($result['createdDate'] ?? null),
            'editedBy' => $this->nullableString($result['editedBy'] ?? null),
            'editedAt' => $this->nullableString($result['editedDate'] ?? null),
        ]);
    }

    /**
     * The body of POST /customer and PUT /customer/{id}. Fields without a
     * value are left out; the rows are always sent, as the ERP replaces them.
     *
     * @return array<string, mixed>
     */
    public function requestFrom(CustomerDraft $draft): array
    {
        $address = [];

        foreach (self::ADDRESS_FIELDS as $field => $vendor) {
            $address[$vendor] = $draft->{$field};
        }

        return [
            ...self::filled([
                'customerName' => $draft->name,
                'customerCode' => $draft->code,
                'customerCategoryID' => $draft->categoryId,
                'paymentID' => $draft->paymentId,
                'paymentDueDays' => $draft->paymentDueDays,
                'salesRepID' => $draft->salesRepId,
                'receivableCoaNo' => $draft->receivableCoaNo,
                'vatSubject' => (int) $draft->vatSubject,
                'lockVAT' => (int) $draft->lockVat,
                'NPWP' => $draft->npwp,
                'customerTaxName' => $draft->taxName,
                ...$address,
            ]),
            'customerTax' => $this->taxRequest($draft->taxAddress),
            'customerPic' => array_map(static fn (CustomerContact $pic): array => self::filled([
                'picCustomerID' => $pic->id,
                'greetingID' => $pic->greetingId,
                'picName' => $pic->name,
                'cellPhone' => $pic->cellPhone,
                'email' => ContactEmail::forRequest($pic->email),
                'flagDefault' => (int) $pic->isDefault,
                'flagSendingSOEmail' => (int) $pic->sendSoEmail,
                'flagActive' => (int) $pic->active,
            ]), $draft->pics),
            'customerBranch' => array_map(static fn (CustomerBranch $branch): array => self::filled([
                'customerBranchID' => $branch->id,
                'branchName' => $branch->name,
                'flagActive' => (int) $branch->active,
            ]), $draft->branches),
            'customerBank' => array_map(static fn (CustomerBankAccount $bank): array => self::filled([
                'customerBankID' => $bank->id,
                'bankName' => $bank->bankName,
                'bankAccountName' => $bank->accountName,
                'bankAccountNumber' => $bank->accountNumber,
                'flagActive' => (int) $bank->active,
            ]), $draft->banks),
        ];
    }

    /**
     * The new customer's id from a create's result ("returns its
     * customerID"), or null when it carries none.
     */
    public function createdIdFrom(mixed $result): ?int
    {
        if (is_array($result)) {
            return $this->nullableId($result['customerID'] ?? null);
        }

        return $this->nullableId($result);
    }

    /**
     * The reference numbers of the documents that keep a customer from being
     * deleted: the result maps each transaction type to a list of numbers.
     *
     * @return list<string>
     */
    public function blockingDocumentsFrom(mixed $result): array
    {
        if (! is_array($result)) {
            return [];
        }

        $numbers = [];

        foreach ($result as $type => $references) {
            foreach (is_array($references) ? $references : [$references] as $reference) {
                if (is_scalar($reference) && (string) $reference !== '') {
                    $numbers[] = is_string($type) ? $type.' '.$reference : (string) $reference;
                }
            }
        }

        return $numbers;
    }

    /**
     * @return array<string, mixed>
     */
    private function taxRequest(CustomerTaxAddress $tax): array
    {
        $body = ['flagReferAddress' => (int) $tax->referMain];

        foreach (self::TAX_FIELDS as $field => $vendor) {
            $body[$vendor] = $tax->{$field};
        }

        return self::filled($body);
    }

    private function taxAddressFrom(mixed $tax): CustomerTaxAddress
    {
        if (! is_array($tax)) {
            return new CustomerTaxAddress(referMain: true);
        }

        $fields = ['referMain' => $this->flag($tax['flagReferAddress'] ?? null) ?? true];

        foreach (self::TAX_FIELDS as $field => $vendor) {
            $fields[$field] = $this->nullableString($tax[$vendor] ?? null);
        }

        return new CustomerTaxAddress(...$fields);
    }

    /**
     * @return list<CustomerContact>
     */
    private function contactsFrom(mixed $rows): array
    {
        return array_map(fn (array $row): CustomerContact => new CustomerContact(
            id: $this->nullableId($row['picCustomerID'] ?? null),
            greetingId: $this->nullableId($row['greetingID'] ?? null),
            name: $this->stringOr($row['picName'] ?? null, ''),
            cellPhone: $this->trimmed($row['cellPhone'] ?? null),
            email: $this->trimmed($row['email'] ?? null),
            isDefault: $this->flag($row['flagDefault'] ?? null) ?? false,
            sendSoEmail: $this->flag($row['flagSendingSOEmail'] ?? null) ?? false,
            active: $this->flag($row['flagActive'] ?? null) ?? true,
        ), self::rows($rows));
    }

    /**
     * @return list<CustomerBranch>
     */
    private function branchesFrom(mixed $rows): array
    {
        return array_map(fn (array $row): CustomerBranch => new CustomerBranch(
            id: $this->nullableId($row['customerBranchID'] ?? null),
            name: $this->stringOr($row['branchName'] ?? null, ''),
            active: $this->flag($row['flagActive'] ?? null) ?? true,
        ), self::rows($rows));
    }

    /**
     * @return list<CustomerBankAccount>
     */
    private function banksFrom(mixed $rows): array
    {
        return array_map(fn (array $row): CustomerBankAccount => new CustomerBankAccount(
            id: $this->nullableId($row['customerBankID'] ?? null),
            bankName: $this->nullableString($row['bankName'] ?? null),
            accountName: $this->nullableString($row['bankAccountName'] ?? null),
            accountNumber: $this->accountNumber($row['bankAccountNumber'] ?? null),
            active: $this->flag($row['flagActive'] ?? null) ?? true,
        ), self::rows($rows));
    }

    private function trimmed(mixed $value): ?string
    {
        return $this->nullableString(is_string($value) ? trim($value) : null);
    }

    /**
     * @return list<array<mixed>>
     */
    private static function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /**
     * The fields that have a value; null and '' are left out.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function filled(array $fields): array
    {
        return array_filter($fields, static fn (mixed $value): bool => $value !== null && $value !== '');
    }
}
