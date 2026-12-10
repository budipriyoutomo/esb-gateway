<?php

namespace App\Http\Requests\Customers;

use App\Authorization\Permission;
use App\Domain\Canonical\CustomerBankAccount;
use App\Domain\Canonical\CustomerBranch;
use App\Domain\Canonical\CustomerContact;
use App\Domain\Canonical\CustomerDraft;
use App\Domain\Canonical\CustomerTaxAddress;
use App\Http\Requests\BaseFormRequest;
use App\Integrations\ESB\ContactEmail;
use App\Support\CustomerGreetings;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A customer to create, or to replace an existing one with ([ESB-074]).
 *
 * Mirrors the vendor schema of POST /customer (PUT takes the same): the
 * lengths are the vendor's. At least one contact, exactly one of them the
 * default; a contact's greeting is one of config esb.customer_greetings.
 * Rows carry their ERP id when they exist, as the ERP's update replaces them.
 * Field names are the gateway's own; the mapper translates them.
 */
class SaveCustomerRequest extends BaseFormRequest
{
    /** Gateway address field => the vendor's maximum length. */
    private const ADDRESS_LENGTHS = [
        'address' => 200,
        'block' => 10,
        'number' => 10,
        'rt' => 10,
        'rw' => 10,
        'subDistrict' => 50,
        'district' => 50,
        'city' => 50,
        'state' => 50,
        'country' => 50,
        'zipCode' => 10,
        'phone1' => 20,
        'phone2' => 20,
        'fax' => 20,
        'notes' => 200,
    ];

    /** Tax-address field => the vendor's maximum length. */
    private const TAX_LENGTHS = [
        'address' => 200,
        'block' => 10,
        'number' => 10,
        'rt' => 10,
        'rw' => 10,
        'subDistrict' => 200,
        'district' => 200,
        'city' => 200,
        'state' => 200,
        'country' => 200,
        'zipCode' => 10,
        'phone' => 20,
    ];

    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::InvokeEsbOperations, Permission::ManageCustomers);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:50'],
            'code' => ['nullable', 'string', 'max:20'],
            'categoryId' => ['nullable', 'integer', 'min:1'],
            'paymentId' => ['required', 'integer', Rule::in([1, 2])],
            'paymentDueDays' => ['nullable', 'integer', 'min:1', 'max:999'],
            'salesRepId' => ['nullable', 'integer', 'min:1'],
            'receivableCoaNo' => ['nullable', 'string', 'max:20'],
            'vatSubject' => ['required', 'boolean'],
            'lockVat' => ['required', 'boolean'],
            'npwp' => ['nullable', 'string', 'max:50'],
            'taxName' => ['nullable', 'string', 'max:50'],
            'taxAddress' => ['required', 'array'],
            'taxAddress.referMain' => ['required', 'boolean'],
            'pics' => ['required', 'array', 'min:1', 'max:50'],
            'pics.*.id' => ['nullable', 'integer', 'min:1'],
            'pics.*.greetingId' => ['required', 'integer', Rule::in(CustomerGreetings::ids())],
            'pics.*.name' => ['required', 'string', 'max:50'],
            'pics.*.cellPhone' => ['nullable', 'string', 'max:20'],
            // filter, not RFC: the ERP refuses an address without a domain dot.
            'pics.*.email' => ['nullable', 'string', 'max:50', static function (string $attribute, mixed $value, \Closure $fail): void {
                // As master sync checks it: the ERP's own "_@_._" passes.
                if (! ContactEmail::accepted($value)) {
                    $fail('The :attribute field must be a valid email address.');
                }
            }],
            'pics.*.isDefault' => ['required', 'boolean'],
            'pics.*.sendSoEmail' => ['required', 'boolean'],
            'pics.*.active' => ['required', 'boolean'],
            'branches' => ['present', 'array', 'max:200'],
            'branches.*.id' => ['nullable', 'integer', 'min:1'],
            'branches.*.name' => ['required', 'string', 'max:50'],
            'branches.*.active' => ['required', 'boolean'],
            'banks' => ['present', 'array', 'max:50'],
            'banks.*.id' => ['nullable', 'integer', 'min:1'],
            'banks.*.bankName' => ['nullable', 'string', 'max:200'],
            'banks.*.accountName' => ['nullable', 'string', 'max:200'],
            'banks.*.accountNumber' => ['nullable', 'string', 'max:200'],
            'banks.*.active' => ['required', 'boolean'],
        ];

        foreach (self::ADDRESS_LENGTHS as $field => $max) {
            $rules[$field] = ['nullable', 'string', 'max:'.$max];
        }

        foreach (self::TAX_LENGTHS as $field => $max) {
            $rules['taxAddress.'.$field] = ['nullable', 'string', 'max:'.$max];
        }

        return $rules;
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $pics = $this->input('pics');

                if (! is_array($pics) || $pics === []) {
                    return;
                }

                $defaults = count(array_filter($pics, static fn (mixed $pic): bool => is_array($pic) && filter_var($pic['isDefault'] ?? false, FILTER_VALIDATE_BOOLEAN)));

                if ($defaults !== 1) {
                    $validator->errors()->add('pics', 'Mark exactly one contact as the default.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'pics.required' => 'Add at least one contact.',
            'pics.min' => 'Add at least one contact.',
            'pics.*.greetingId.in' => 'Choose one of the greetings the gateway knows.',
        ];
    }

    public function toDraft(): CustomerDraft
    {
        $address = [];

        foreach (array_keys(self::ADDRESS_LENGTHS) as $field) {
            $address[$field] = $this->validatedString($field);
        }

        $tax = ['referMain' => $this->boolean('taxAddress.referMain')];

        foreach (array_keys(self::TAX_LENGTHS) as $field) {
            $tax[$field] = self::text($this->validated('taxAddress.'.$field));
        }

        return new CustomerDraft(...[
            'name' => trim((string) $this->validatedString('name')),
            'code' => self::text($this->validated('code')),
            'categoryId' => $this->validatedInt('categoryId'),
            'paymentId' => (int) $this->validatedInt('paymentId'),
            'paymentDueDays' => $this->validatedInt('paymentDueDays'),
            'salesRepId' => $this->validatedInt('salesRepId'),
            'receivableCoaNo' => self::text($this->validated('receivableCoaNo')),
            'vatSubject' => $this->boolean('vatSubject'),
            'lockVat' => $this->boolean('lockVat'),
            'npwp' => self::text($this->validated('npwp')),
            'taxName' => self::text($this->validated('taxName')),
            ...$address,
            'taxAddress' => new CustomerTaxAddress(...$tax),
            'pics' => array_map(static fn (array $pic): CustomerContact => new CustomerContact(
                id: self::id($pic['id'] ?? null),
                greetingId: self::id($pic['greetingId'] ?? null),
                name: trim((string) $pic['name']),
                cellPhone: self::text($pic['cellPhone'] ?? null),
                email: self::text($pic['email'] ?? null),
                isDefault: (bool) filter_var($pic['isDefault'], FILTER_VALIDATE_BOOLEAN),
                sendSoEmail: (bool) filter_var($pic['sendSoEmail'], FILTER_VALIDATE_BOOLEAN),
                active: (bool) filter_var($pic['active'], FILTER_VALIDATE_BOOLEAN),
            ), self::rowsOf($this->validated('pics'))),
            'branches' => array_map(static fn (array $branch): CustomerBranch => new CustomerBranch(
                id: self::id($branch['id'] ?? null),
                name: trim((string) $branch['name']),
                active: (bool) filter_var($branch['active'], FILTER_VALIDATE_BOOLEAN),
            ), self::rowsOf($this->validated('branches'))),
            'banks' => array_map(static fn (array $bank): CustomerBankAccount => new CustomerBankAccount(
                id: self::id($bank['id'] ?? null),
                bankName: self::text($bank['bankName'] ?? null),
                accountName: self::text($bank['accountName'] ?? null),
                accountNumber: self::text($bank['accountNumber'] ?? null),
                active: (bool) filter_var($bank['active'], FILTER_VALIDATE_BOOLEAN),
            ), self::rowsOf($this->validated('banks'))),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rowsOf(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function id(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
