<?php

namespace App\Http\Requests\Finance;

use App\Authorization\Permission;
use App\Domain\Canonical\ReceiptDraft;
use App\Domain\Canonical\ReceiptDraftLine;
use App\Domain\Canonical\ReceiptPayment;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * A receipt to create or replace ([ESB-064]), checked against the vendor's
 * schema before anything reaches the ESB:
 *
 * - cash (paymentId 1) needs the cash / bank account and takes no credit
 *   term or reference; credit (2) needs the customer and the credit term
 *   (1-99999 days) and takes no cash / bank account;
 * - reference up to 100, notes up to 1000, each line's description up to 100;
 * - rate > 0 (a rate of 0 converts nothing).
 *
 * The gateway's own rules, which the vendor does not state: every line has
 * an amount above 0 (decimal(20,4)), and at most 500 lines. The end period
 * and every "must exist" are the ERP's to check.
 */
class SaveReceiptRequest extends BaseFormRequest
{
    public const MAX_LINES = 500;

    public const NOTES_MAX = 1000;

    public const REFERENCE_MAX = 100;

    public const DESCRIPTION_MAX = 100;

    public const CREDIT_TERM_MAX = 99999;

    /** A bound on amounts and rates; the vendor documents 20 digits, 4 decimals. */
    private const AMOUNT_MAX = 9999999999999999;

    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::InvokeEsbOperations, Permission::ManageReceipts);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $cash = (string) ReceiptPayment::Cash->value;
        $credit = (string) ReceiptPayment::Credit->value;

        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'branchId' => ['required', 'integer', 'min:1'],
            'paymentId' => ['required', 'integer', Rule::enum(ReceiptPayment::class)],
            'currencyId' => ['required', 'integer', 'min:1'],
            'rate' => ['required', 'numeric', 'gt:0', 'max:'.self::AMOUNT_MAX],
            'cashAccount' => ['nullable', 'string', 'max:32', 'required_if:paymentId,'.$cash, 'prohibited_if:paymentId,'.$credit],
            'customerId' => ['nullable', 'integer', 'min:1', 'required_if:paymentId,'.$credit],
            'creditTermDays' => ['nullable', 'integer', 'min:1', 'max:'.self::CREDIT_TERM_MAX, 'required_if:paymentId,'.$credit, 'prohibited_if:paymentId,'.$cash],
            'reference' => ['nullable', 'string', 'max:'.self::REFERENCE_MAX, 'prohibited_if:paymentId,'.$cash],
            'notes' => ['nullable', 'string', 'max:'.self::NOTES_MAX],
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*' => ['array'],
            'lines.*.branchId' => ['required', 'integer', 'min:1'],
            'lines.*.coaNo' => ['required', 'string', 'max:32'],
            'lines.*.description' => ['required', 'string', 'max:'.self::DESCRIPTION_MAX],
            'lines.*.amount' => ['required', 'numeric', 'gt:0', 'max:'.self::AMOUNT_MAX, 'decimal:0,4'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.required' => 'Add at least one account line.',
            'lines.min' => 'Add at least one account line.',
            'cashAccount.required_if' => 'Choose the cash or bank account the money goes into.',
            'cashAccount.prohibited_if' => 'A credit receipt is not paid into a cash or bank account.',
            'customerId.required_if' => 'A credit receipt needs the customer it is billed to.',
            'creditTermDays.required_if' => 'A credit receipt needs a credit term.',
            'creditTermDays.prohibited_if' => 'A cash receipt has no credit term.',
            'reference.prohibited_if' => 'A cash receipt has no reference.',
            'rate.gt' => 'The rate must be more than 0.',
            'lines.*.amount.gt' => 'The amount must be more than 0.',
        ];
    }

    public function toDraft(): ReceiptDraft
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = $this->validated('lines');

        return new ReceiptDraft(
            date: (string) $this->validatedString('date'),
            branchId: (int) $this->validatedInt('branchId'),
            payment: ReceiptPayment::from((int) $this->validatedInt('paymentId')),
            currencyId: (int) $this->validatedInt('currencyId'),
            rate: self::number($this->validated('rate')) ?? 1,
            cashAccount: $this->validatedString('cashAccount'),
            customerId: $this->validatedInt('customerId'),
            creditTermDays: $this->validatedInt('creditTermDays'),
            reference: $this->validatedString('reference'),
            notes: $this->validatedString('notes'),
            lines: array_map(
                static fn (array $line): ReceiptDraftLine => new ReceiptDraftLine(
                    branchId: (int) $line['branchId'],
                    accountNumber: (string) $line['coaNo'],
                    description: (string) $line['description'],
                    amount: self::number($line['amount'] ?? null) ?? 0,
                ),
                $lines,
            ),
        );
    }

    private static function number(mixed $value): int|float|null
    {
        return is_numeric($value) ? $value + 0 : null;
    }
}
