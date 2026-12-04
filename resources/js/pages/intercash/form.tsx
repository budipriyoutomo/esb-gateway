import { Head, useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { LookupCombobox } from '@/components/lookup-combobox';
import { RecordForm, RecordFormField } from '@/components/record-form';
import { Input } from '@/components/ui/input';
import type { LookupOption } from '@/lib/lookups';
import {
    index as indexRoute,
    show as showRoute,
    store as storeRoute,
    update as updateRoute,
} from '@/routes/intercash';
import type { Intercash } from '@/types/finance';

type Props = {
    transfer: Intercash | null;
};

type Picked = { id: number | null; label: string | null };

type Account = { coaNo: string | null; label: string | null };

type Side = {
    branch: Picked;
    account: Account;
    currency: Picked;
    rate: number | null;
};

type FormData = {
    date: string;
    source: Side;
    destination: Side;
    amount: number | null;
    otherExpenses: number | null;
    otherExpensesAccount: Account;
    notes: string;
};

/** Mirrors SaveIntercashRequest. */
const NOTES_MAX = 1000;

const NONE: Picked = { id: null, label: null };
const NO_ACCOUNT: Account = { coaNo: null, label: null };
const NEW_SIDE: Side = {
    branch: NONE,
    account: NO_ACCOUNT,
    currency: NONE,
    rate: 1,
};

function picked(id: number | null, label: string | null): Picked {
    return id === null ? NONE : { id, label };
}

function account(number: string | null, name: string | null): Account {
    return number === null
        ? NO_ACCOUNT
        : {
              coaNo: number,
              label: [number, name].filter((part) => part !== null).join(' — '),
          };
}

function fromOption(option: LookupOption | null): Picked {
    return option === null
        ? NONE
        : { id: Number(option.value), label: option.label };
}

function accountFrom(option: LookupOption | null): Account {
    return option === null
        ? NO_ACCOUNT
        : { coaNo: option.value, label: `${option.value} — ${option.label}` };
}

/** The ERP may send a time with the date; the field takes YYYY-MM-DD. */
function day(value: string | null): string {
    return value === null ? '' : value.slice(0, 10);
}

function initial(transfer: Intercash | null): FormData {
    if (transfer === null) {
        return {
            date: '',
            source: NEW_SIDE,
            destination: NEW_SIDE,
            amount: null,
            otherExpenses: null,
            otherExpensesAccount: NO_ACCOUNT,
            notes: '',
        };
    }

    return {
        date: day(transfer.date),
        source: {
            branch: picked(transfer.sourceBranchId, transfer.sourceBranchName),
            account: account(
                transfer.sourceAccountNumber,
                transfer.sourceAccountName,
            ),
            currency: picked(
                transfer.sourceCurrencyId,
                transfer.sourceCurrencySign,
            ),
            rate: transfer.sourceRate ?? 1,
        },
        destination: {
            branch: picked(
                transfer.destinationBranchId,
                transfer.destinationBranchName,
            ),
            account: account(
                transfer.destinationAccountNumber,
                transfer.destinationAccountName,
            ),
            currency: picked(
                transfer.destinationCurrencyId,
                transfer.destinationCurrencySign,
            ),
            rate: transfer.destinationRate ?? 1,
        },
        amount: transfer.amount,
        // 0 is "none": the field stays empty.
        otherExpenses: transfer.otherExpenses || null,
        otherExpensesAccount: account(
            transfer.otherExpensesAccountNumber,
            transfer.otherExpensesAccountName,
        ),
        notes: transfer.notes ?? '',
    };
}

/** What the server's SaveIntercashRequest takes. */
function payload(data: FormData) {
    return {
        date: data.date,
        sourceBranchId: data.source.branch.id,
        sourceAccount: data.source.account.coaNo,
        sourceCurrencyId: data.source.currency.id,
        sourceRate: data.source.rate,
        destinationBranchId: data.destination.branch.id,
        destinationAccount: data.destination.account.coaNo,
        destinationCurrencyId: data.destination.currency.id,
        destinationRate: data.destination.rate,
        amount: data.amount,
        otherExpenses: data.otherExpenses,
        otherExpensesAccount: data.otherExpensesAccount.coaNo,
        notes: data.notes,
    };
}

/** A number input's value: '' is "not given". */
function numberOrNull(value: string): number | null {
    return value === '' ? null : Number(value);
}

/**
 * One side of the transfer: the branch, its cash / bank account, the
 * currency and rate. Another branch has other accounts, so changing it
 * clears the account.
 */
function SideFields({
    prefix,
    title,
    side,
    errors,
    onChange,
}: {
    prefix: 'source' | 'destination';
    title: 'From' | 'To';
    side: Side;
    errors: Record<string, string | undefined>;
    onChange: (side: Side) => void;
}) {
    return (
        <fieldset className="grid gap-4 sm:grid-cols-2">
            <legend className="mb-2 text-base font-semibold">{title}</legend>
            <div className="grid gap-2">
                <LookupCombobox
                    id={`${prefix}BranchId`}
                    label={`${title} branch`}
                    kind="branches"
                    value={
                        side.branch.id === null ? null : String(side.branch.id)
                    }
                    selectedLabel={side.branch.label}
                    onChange={(option) =>
                        onChange({
                            ...side,
                            branch: fromOption(option),
                            account: NO_ACCOUNT,
                        })
                    }
                    placeholder="Choose a branch"
                />
                <InputError message={errors[`${prefix}BranchId`]} />
            </div>
            <div className="grid gap-2">
                <LookupCombobox
                    id={`${prefix}Account`}
                    label={`${title} account`}
                    kind="cash-bank-accounts"
                    branchId={side.branch.id}
                    value={side.account.coaNo}
                    selectedLabel={side.account.label}
                    onChange={(option) =>
                        onChange({ ...side, account: accountFrom(option) })
                    }
                    placeholder="Choose a cash or bank account"
                />
                <InputError message={errors[`${prefix}Account`]} />
            </div>
            <div className="grid gap-2">
                <LookupCombobox
                    id={`${prefix}CurrencyId`}
                    label={`${title} currency`}
                    kind="currencies"
                    value={
                        side.currency.id === null
                            ? null
                            : String(side.currency.id)
                    }
                    selectedLabel={side.currency.label}
                    onChange={(option) =>
                        onChange({ ...side, currency: fromOption(option) })
                    }
                    placeholder="Choose a currency"
                />
                <InputError message={errors[`${prefix}CurrencyId`]} />
            </div>
            <RecordFormField
                id={`${prefix}Rate`}
                label={`${title} rate`}
                error={errors[`${prefix}Rate`]}
            >
                <Input
                    id={`${prefix}Rate`}
                    type="number"
                    inputMode="decimal"
                    step="any"
                    min={0}
                    value={side.rate ?? ''}
                    onChange={(event) =>
                        onChange({
                            ...side,
                            rate: numberOrNull(event.target.value),
                        })
                    }
                />
            </RecordFormField>
        </fieldset>
    );
}

/**
 * Create or edit an intercash transfer ([ESB-068], S3): money moved from
 * one cash / bank account to another, possibly across branches and
 * currencies. The ERP computes each side's total and checks the accounts
 * and the period; its refusals come back on the fields they name.
 */
export default function IntercashForm({ transfer }: Props) {
    const form = useForm<FormData>(initial(transfer));
    const errors = form.errors as Record<string, string | undefined>;
    const { data } = form;
    const title = transfer
        ? `Edit ${transfer.number}`
        : 'New intercash transfer';
    const backHref = transfer
        ? showRoute(transfer.number).url
        : indexRoute().url;

    function submit() {
        form.transform((current) => payload(current));

        if (transfer) {
            form.put(updateRoute(transfer.number).url);
        } else {
            form.post(storeRoute().url);
        }
    }

    return (
        <>
            <Head title={title} />

            <RecordForm
                title={title}
                description="Saved in the ERP straight away; it still has to be authorized there. The ERP computes each side's total."
                back={{
                    href: backHref,
                    label: transfer ? transfer.number : 'Intercash',
                }}
                cancelHref={backHref}
                submitLabel={transfer ? 'Save changes' : 'Create transfer'}
                onSubmit={submit}
                processing={form.processing}
                isDirty={form.isDirty}
                formError={errors.form}
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <RecordFormField id="date" label="Date" error={errors.date}>
                        <Input
                            id="date"
                            type="date"
                            value={data.date}
                            onChange={(event) =>
                                form.setData('date', event.target.value)
                            }
                        />
                    </RecordFormField>
                    <RecordFormField
                        id="amount"
                        label="Amount"
                        error={errors.amount}
                    >
                        <Input
                            id="amount"
                            type="number"
                            inputMode="decimal"
                            step="0.0001"
                            min={0}
                            value={data.amount ?? ''}
                            onChange={(event) =>
                                form.setData(
                                    'amount',
                                    numberOrNull(event.target.value),
                                )
                            }
                        />
                    </RecordFormField>
                </div>

                <SideFields
                    prefix="source"
                    title="From"
                    side={data.source}
                    errors={errors}
                    onChange={(side) => form.setData('source', side)}
                />
                <SideFields
                    prefix="destination"
                    title="To"
                    side={data.destination}
                    errors={errors}
                    onChange={(side) => form.setData('destination', side)}
                />

                <div className="grid gap-4 sm:grid-cols-2">
                    <RecordFormField
                        id="otherExpenses"
                        label="Other expenses (optional)"
                        error={errors.otherExpenses}
                    >
                        <Input
                            id="otherExpenses"
                            type="number"
                            inputMode="decimal"
                            step="0.0001"
                            min={0}
                            value={data.otherExpenses ?? ''}
                            onChange={(event) =>
                                form.setData(
                                    'otherExpenses',
                                    numberOrNull(event.target.value),
                                )
                            }
                        />
                    </RecordFormField>
                    <div className="grid gap-2">
                        <LookupCombobox
                            id="otherExpensesAccount"
                            label="Other expenses account"
                            kind="coa-accounts"
                            value={data.otherExpensesAccount.coaNo}
                            selectedLabel={data.otherExpensesAccount.label}
                            onChange={(option) =>
                                form.setData(
                                    'otherExpensesAccount',
                                    accountFrom(option),
                                )
                            }
                            placeholder="Search accounts"
                        />
                        <InputError message={errors.otherExpensesAccount} />
                    </div>
                    <div className="sm:col-span-2">
                        <RecordFormField
                            id="notes"
                            label="Notes"
                            error={errors.notes}
                        >
                            <Input
                                id="notes"
                                maxLength={NOTES_MAX}
                                value={data.notes}
                                onChange={(event) =>
                                    form.setData('notes', event.target.value)
                                }
                            />
                        </RecordFormField>
                    </div>
                </div>
            </RecordForm>
        </>
    );
}
