<?php

namespace App\Http\Requests\Finance;

use App\Authorization\Permission;
use App\Domain\Canonical\IntercashDraft;
use App\Http\Requests\BaseFormRequest;

/**
 * An intercash transfer to create or replace ([ESB-068]), checked before
 * anything reaches the ESB.
 *
 * The vendor's rules: date, both branches, accounts (up to 20), currencies
 * and rates, and the amount are required; notes up to 1000.
 *
 * The gateway's own rules, which the vendor does not state: rates and the
 * amount above 0, the destination account other than the source account,
 * and other expenses (above 0) together with their account. Every "must
 * exist" is the ERP's to check.
 */
class SaveIntercashRequest extends BaseFormRequest
{
    public const NOTES_MAX = 1000;

    public const ACCOUNT_MAX = 20;

    /** A bound on amounts and rates. */
    private const AMOUNT_MAX = 9999999999999999;

    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::InvokeEsbOperations, Permission::ManageIntercash);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $amount = ['numeric', 'gt:0', 'max:'.self::AMOUNT_MAX];

        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'sourceBranchId' => ['required', 'integer', 'min:1'],
            'sourceAccount' => ['required', 'string', 'max:'.self::ACCOUNT_MAX],
            'sourceCurrencyId' => ['required', 'integer', 'min:1'],
            'sourceRate' => ['required', ...$amount],
            'destinationBranchId' => ['required', 'integer', 'min:1'],
            'destinationAccount' => ['required', 'string', 'max:'.self::ACCOUNT_MAX, 'different:sourceAccount'],
            'destinationCurrencyId' => ['required', 'integer', 'min:1'],
            'destinationRate' => ['required', ...$amount],
            'amount' => ['required', ...$amount, 'decimal:0,4'],
            'otherExpenses' => ['nullable', ...$amount, 'decimal:0,4', 'required_with:otherExpensesAccount'],
            'otherExpensesAccount' => ['nullable', 'string', 'max:'.self::ACCOUNT_MAX, 'required_with:otherExpenses'],
            'notes' => ['nullable', 'string', 'max:'.self::NOTES_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'destinationAccount.different' => 'Choose another account than the one the money leaves.',
            'sourceRate.gt' => 'The rate must be more than 0.',
            'destinationRate.gt' => 'The rate must be more than 0.',
            'amount.gt' => 'The amount must be more than 0.',
            'otherExpenses.gt' => 'Other expenses must be more than 0, or left empty.',
            'otherExpenses.required_with' => 'Enter the other expenses for this account, or clear the account.',
            'otherExpensesAccount.required_with' => 'Choose the account the other expenses are booked to.',
        ];
    }

    public function toDraft(): IntercashDraft
    {
        return new IntercashDraft(
            date: (string) $this->validatedString('date'),
            sourceBranchId: (int) $this->validatedInt('sourceBranchId'),
            sourceAccount: (string) $this->validatedString('sourceAccount'),
            sourceCurrencyId: (int) $this->validatedInt('sourceCurrencyId'),
            sourceRate: self::number($this->validated('sourceRate')) ?? 1,
            destinationBranchId: (int) $this->validatedInt('destinationBranchId'),
            destinationAccount: (string) $this->validatedString('destinationAccount'),
            destinationCurrencyId: (int) $this->validatedInt('destinationCurrencyId'),
            destinationRate: self::number($this->validated('destinationRate')) ?? 1,
            amount: self::number($this->validated('amount')) ?? 0,
            otherExpenses: self::number($this->validated('otherExpenses')),
            otherExpensesAccount: $this->validatedString('otherExpensesAccount'),
            notes: $this->validatedString('notes'),
        );
    }

    private static function number(mixed $value): int|float|null
    {
        return is_numeric($value) ? $value + 0 : null;
    }
}
