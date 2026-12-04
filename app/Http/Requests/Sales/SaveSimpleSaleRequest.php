<?php

namespace App\Http\Requests\Sales;

use App\Authorization\Permission;
use App\Domain\Canonical\SimpleSaleDraft;
use App\Domain\Canonical\SimpleSaleDraftCost;
use App\Domain\Canonical\SimpleSaleDraftLine;
use App\Domain\Canonical\SimpleSalePayment;
use App\Domain\Canonical\SimpleSaleType;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * A simple sale to create or replace ([ESB-060]), checked against the
 * vendor's schema before anything reaches the ESB:
 *
 * - type (1 goods | 2 services), payment (1 cash | 2 credit), date, branch,
 *   location, customer, currency and a rate >= 0; a cash sale needs the cash
 *   account (coaNo, up to 20);
 * - customer address up to 200, notes up to 1000;
 * - `lines`: at least one, product details unique, qty > 0, price,
 *   discount and discount % >= 0, notes up to 100;
 * - `costs`: account (up to 20), amount and notes (up to 200), all required.
 *
 * No total, tax amount or tax rate is taken: the ERP computes them. Whether
 * the customer, the stock, the accounts and the period fit is the ERP's to
 * judge. The row count, the dues, and the lengths of the VAT invoice and
 * external numbers and the foot note are bounded by the gateway (the vendor
 * documents none).
 */
class SaveSimpleSaleRequest extends BaseFormRequest
{
    public const MAX_ROWS = 200;

    public const NOTES_MAX = 1000;

    public const ADDRESS_MAX = 200;

    public const LINE_NOTES_MAX = 100;

    public const COST_NOTES_MAX = 200;

    /** A bound on amounts; the vendor's columns are Decimal(20,4). */
    private const AMOUNT_MAX = 9999999999999999;

    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::InvokeEsbOperations, Permission::ManageSimpleSales);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $amount = ['numeric', 'max:'.self::AMOUNT_MAX, 'decimal:0,4'];

        return [
            'typeId' => ['required', 'integer', Rule::enum(SimpleSaleType::class)],
            'paymentId' => ['required', 'integer', Rule::enum(SimpleSalePayment::class)],
            'date' => ['required', 'date_format:Y-m-d'],
            'branchId' => ['required', 'integer', 'min:1'],
            'locationId' => ['required', 'integer', 'min:1'],
            'customerId' => ['required', 'integer', 'min:1'],
            'customerBranchId' => ['nullable', 'integer', 'min:1'],
            'customerAddress' => ['nullable', 'string', 'max:'.self::ADDRESS_MAX],
            'salesRepId' => ['nullable', 'integer', 'min:1'],
            'currencyId' => ['required', 'integer', 'min:1'],
            'rate' => ['required', 'min:0', ...$amount],
            'dueDays' => ['nullable', 'integer', 'min:0', 'max:999'],
            'cashAccount' => [
                Rule::requiredIf(fn (): bool => (int) $this->input('paymentId') === SimpleSalePayment::Cash->value),
                'nullable',
                'string',
                'max:20',
            ],
            'vatInvoiceNumber' => ['nullable', 'string', 'max:64'],
            'externalNumber' => ['nullable', 'string', 'max:100'],
            'footNote' => ['nullable', 'string', 'max:'.self::NOTES_MAX],
            'notes' => ['nullable', 'string', 'max:'.self::NOTES_MAX],

            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS],
            'lines.*' => ['array'],
            'lines.*.id' => ['nullable', 'integer', 'min:1'],
            'lines.*.productDetailId' => ['required', 'integer', 'min:1', 'distinct'],
            'lines.*.qty' => ['required', 'gt:0', ...$amount],
            'lines.*.price' => ['required', 'min:0', ...$amount],
            'lines.*.discount' => ['nullable', 'min:0', ...$amount],
            'lines.*.discountPercent' => ['nullable', 'min:0', 'max:100', 'decimal:0,4'],
            'lines.*.taxId' => ['nullable', 'integer', 'min:1'],
            'lines.*.luxury' => ['nullable', 'boolean'],
            'lines.*.notes' => ['nullable', 'string', 'max:'.self::LINE_NOTES_MAX],

            'costs' => ['nullable', 'array', 'max:'.self::MAX_ROWS],
            'costs.*' => ['array'],
            'costs.*.id' => ['nullable', 'integer', 'min:1'],
            'costs.*.accountNumber' => ['required', 'string', 'max:20'],
            'costs.*.amount' => ['required', ...$amount],
            'costs.*.notes' => ['required', 'string', 'max:'.self::COST_NOTES_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'cashAccount.required' => 'Choose the cash or bank account the payment goes to.',
            'lines.required' => 'Add at least one item.',
            'lines.min' => 'Add at least one item.',
            'lines.*.productDetailId.required' => 'Choose a product.',
            'lines.*.productDetailId.distinct' => 'Each product can be listed once.',
            'lines.*.qty.required' => 'Enter the quantity.',
            'lines.*.qty.gt' => 'The quantity must be more than 0.',
            'lines.*.price.required' => 'Enter the price.',
            'costs.*.accountNumber.required' => 'Choose an account.',
            'costs.*.amount.required' => 'Enter the amount.',
            'costs.*.notes.required' => 'Describe the cost.',
        ];
    }

    public function toDraft(): SimpleSaleDraft
    {
        $payment = SimpleSalePayment::from((int) $this->validated('paymentId'));

        /** @var array<array-key, array<string, mixed>> $lines Keyed as the browser sent them. */
        $lines = $this->validated('lines');
        /** @var array<array-key, array<string, mixed>> $costs */
        $costs = $this->validated('costs') ?? [];

        return new SimpleSaleDraft(
            type: SimpleSaleType::from((int) $this->validated('typeId')),
            payment: $payment,
            date: (string) $this->validatedString('date'),
            branchId: (int) $this->validated('branchId'),
            locationId: (int) $this->validated('locationId'),
            customerId: (int) $this->validated('customerId'),
            currencyId: (int) $this->validated('currencyId'),
            rate: self::number($this->validated('rate')) ?? 0,
            lines: array_map(static fn (array $line): SimpleSaleDraftLine => new SimpleSaleDraftLine(
                id: self::id($line['id'] ?? null),
                productDetailId: (int) $line['productDetailId'],
                qty: self::number($line['qty']) ?? 0,
                price: self::number($line['price']) ?? 0,
                discount: self::number($line['discount'] ?? null),
                discountPercent: self::number($line['discountPercent'] ?? null),
                taxId: self::id($line['taxId'] ?? null),
                luxury: filter_var($line['luxury'] ?? false, FILTER_VALIDATE_BOOLEAN),
                notes: self::text($line['notes'] ?? null),
            ), array_values($lines)),
            costs: array_map(static fn (array $cost): SimpleSaleDraftCost => new SimpleSaleDraftCost(
                id: self::id($cost['id'] ?? null),
                accountNumber: trim((string) $cost['accountNumber']),
                amount: self::number($cost['amount']) ?? 0,
                notes: trim((string) $cost['notes']),
            ), array_values($costs)),
            customerBranchId: $this->validatedInt('customerBranchId'),
            salesRepId: $this->validatedInt('salesRepId'),
            dueDays: $this->validatedInt('dueDays'),
            cashAccount: $payment === SimpleSalePayment::Cash ? $this->validatedString('cashAccount') : null,
            customerAddress: $this->validatedString('customerAddress'),
            vatInvoiceNumber: $this->validatedString('vatInvoiceNumber'),
            externalNumber: $this->validatedString('externalNumber'),
            footNote: $this->validatedString('footNote'),
            notes: $this->validatedString('notes'),
        );
    }

    private static function number(mixed $value): int|float|null
    {
        return is_numeric($value) ? $value + 0 : null;
    }

    private static function id(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
