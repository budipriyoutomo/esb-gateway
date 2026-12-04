import { Head, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import InputError from '@/components/input-error';
import { LookupCombobox } from '@/components/lookup-combobox';
import { RecordForm, RecordFormField } from '@/components/record-form';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import type { LookupOption } from '@/lib/lookups';
import { index as cashIndexRoute } from '@/routes/cash-received';
import {
    index as indexRoute,
    show as showRoute,
    store as storeRoute,
    update as updateRoute,
} from '@/routes/receipts';
import type { Receipt, ReceiptLine } from '@/types/finance';
import { RECEIPT_PAYMENT } from '@/types/finance';

type Props = {
    receipt: Receipt | null;
    /** From Cash received: the payment is cash, not a choice. */
    cashOnly: boolean;
    /** Branch id → name, from the branch lookup; may be incomplete. */
    branchNames: Record<number, string>;
};

type Picked = { id: number | null; label: string | null };

type Account = { coaNo: string | null; label: string | null };

type Line = {
    key: number;
    branch: Picked;
    account: Account;
    description: string;
    amount: number | null;
};

type FormData = {
    date: string;
    branch: Picked;
    paymentId: number;
    currency: Picked;
    rate: number | null;
    cashAccount: Account;
    customer: Picked;
    creditTermDays: number | null;
    reference: string;
    notes: string;
    lines: Line[];
};

/** Mirrors SaveReceiptRequest. */
const NOTES_MAX = 1000;
const REFERENCE_MAX = 100;
const DESCRIPTION_MAX = 100;
const CREDIT_TERM_MAX = 99999;

const NONE: Picked = { id: null, label: null };
const NO_ACCOUNT: Account = { coaNo: null, label: null };

const selectClass =
    'border-input bg-background focus-visible:border-ring focus-visible:ring-ring/50 h-9 rounded-md border px-3 text-sm shadow-xs outline-none focus-visible:ring-[3px]';

let nextKey = 0;

function emptyLine(branch: Picked = NONE): Line {
    nextKey += 1;

    return {
        key: nextKey,
        branch,
        account: NO_ACCOUNT,
        description: '',
        amount: null,
    };
}

function branchPicked(
    names: Record<number, string>,
    id: number | null,
): Picked {
    return id === null ? NONE : { id, label: names[id] ?? `Branch #${id}` };
}

function accountLabel(
    number: string | null,
    name: string | null,
): string | null {
    return [number, name].filter((part) => part !== null).join(' — ') || null;
}

function lineFrom(line: ReceiptLine, names: Record<number, string>): Line {
    return {
        ...emptyLine(),
        branch: branchPicked(names, line.branchId),
        account: {
            coaNo: line.accountNumber,
            label: accountLabel(line.accountNumber, line.accountName),
        },
        description: line.description ?? '',
        amount: line.amount,
    };
}

/** The ERP may send a time with the date; the field takes YYYY-MM-DD. */
function day(value: string | null): string {
    return value === null ? '' : value.slice(0, 10);
}

function fromOption(option: LookupOption | null): Picked {
    return option === null
        ? NONE
        : { id: Number(option.value), label: option.label };
}

function accountFrom(option: LookupOption | null): Account {
    return option === null
        ? NO_ACCOUNT
        : {
              coaNo: option.value,
              label: `${option.value} — ${option.label}`,
          };
}

function initial(
    receipt: Receipt | null,
    names: Record<number, string>,
): FormData {
    if (receipt === null) {
        return {
            date: '',
            branch: NONE,
            paymentId: RECEIPT_PAYMENT.cash,
            currency: NONE,
            rate: 1,
            cashAccount: NO_ACCOUNT,
            customer: NONE,
            creditTermDays: null,
            reference: '',
            notes: '',
            lines: [emptyLine()],
        };
    }

    return {
        date: day(receipt.date),
        branch: branchPicked(names, receipt.branchId),
        paymentId: receipt.paymentId ?? RECEIPT_PAYMENT.cash,
        currency:
            receipt.currencyId === null
                ? NONE
                : { id: receipt.currencyId, label: receipt.currencyName },
        rate: receipt.rate ?? 1,
        cashAccount:
            receipt.cashAccountNumber === null
                ? NO_ACCOUNT
                : {
                      coaNo: receipt.cashAccountNumber,
                      label: accountLabel(
                          receipt.cashAccountNumber,
                          receipt.cashAccountName,
                      ),
                  },
        customer:
            receipt.customerId === null
                ? NONE
                : { id: receipt.customerId, label: receipt.customerName },
        creditTermDays: receipt.creditTermDays,
        reference: receipt.reference ?? '',
        notes: receipt.notes ?? '',
        lines:
            receipt.lines.length === 0
                ? [emptyLine()]
                : receipt.lines.map((line) => lineFrom(line, names)),
    };
}

/** What the server's SaveReceiptRequest takes. */
function payload(data: FormData) {
    const cash = data.paymentId === RECEIPT_PAYMENT.cash;

    return {
        date: data.date,
        branchId: data.branch.id,
        paymentId: data.paymentId,
        currencyId: data.currency.id,
        rate: data.rate,
        cashAccount: cash ? data.cashAccount.coaNo : null,
        customerId: data.customer.id,
        creditTermDays: cash ? null : data.creditTermDays,
        reference: cash ? '' : data.reference,
        notes: data.notes,
        lines: data.lines.map((line) => ({
            branchId: line.branch.id,
            coaNo: line.account.coaNo,
            description: line.description,
            amount: line.amount,
        })),
    };
}

/** A number input's value: '' is "not given". */
function numberOrNull(value: string): number | null {
    return value === '' ? null : Number(value);
}

/**
 * Create or edit a receipt ([ESB-064], S3). Cash goes into a cash / bank
 * account; credit is billed to a customer with a credit term. From Cash
 * received the payment is cash. The ERP computes the total and checks the
 * period and the accounts; its refusals come back on the fields they name.
 */
export default function ReceiptForm({ receipt, cashOnly, branchNames }: Props) {
    const form = useForm<FormData>(initial(receipt, branchNames));
    const errors = form.errors as Record<string, string | undefined>;
    const { data } = form;
    const cash = data.paymentId === RECEIPT_PAYMENT.cash;
    const title = receipt
        ? `Edit ${receipt.number}`
        : cashOnly
          ? 'New cash receipt'
          : 'New receipt';
    const backHref = receipt
        ? showRoute(receipt.number).url
        : cashOnly
          ? cashIndexRoute().url
          : indexRoute().url;
    const backLabel = receipt
        ? receipt.number
        : cashOnly
          ? 'Cash received'
          : 'Receipts';

    function setLine(key: number, changes: Partial<Line>) {
        form.setData(
            'lines',
            data.lines.map((line) =>
                line.key === key ? { ...line, ...changes } : line,
            ),
        );
    }

    function submit() {
        form.transform((current) => payload(current));

        if (receipt) {
            form.put(updateRoute(receipt.number).url);
        } else {
            form.post(storeRoute().url);
        }
    }

    const customerField = (label: string, placeholder: string) => (
        <div className="grid gap-2">
            <LookupCombobox
                id="customerId"
                label={label}
                kind="customers"
                value={
                    data.customer.id === null ? null : String(data.customer.id)
                }
                selectedLabel={data.customer.label}
                onChange={(option) =>
                    form.setData('customer', fromOption(option))
                }
                placeholder={placeholder}
            />
            <InputError message={errors.customerId} />
        </div>
    );

    return (
        <>
            <Head title={title} />

            <RecordForm
                title={title}
                description="Saved in the ERP straight away; it still has to be authorized there. The ERP computes the total."
                back={{ href: backHref, label: backLabel }}
                cancelHref={backHref}
                submitLabel={receipt ? 'Save changes' : 'Create receipt'}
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
                    <div className="grid gap-2">
                        <LookupCombobox
                            id="branchId"
                            label="Branch"
                            kind="branches"
                            value={
                                data.branch.id === null
                                    ? null
                                    : String(data.branch.id)
                            }
                            selectedLabel={data.branch.label}
                            onChange={(option) =>
                                // Another branch has other cash / bank accounts.
                                form.setData((current) => ({
                                    ...current,
                                    branch: fromOption(option),
                                    cashAccount: NO_ACCOUNT,
                                }))
                            }
                            placeholder="Choose a branch"
                        />
                        <InputError message={errors.branchId} />
                    </div>
                    {!cashOnly && (
                        <RecordFormField
                            id="paymentId"
                            label="Payment"
                            error={errors.paymentId}
                        >
                            <select
                                id="paymentId"
                                className={selectClass}
                                value={data.paymentId}
                                onChange={(event) => {
                                    const paymentId = Number(
                                        event.target.value,
                                    );

                                    // What the other payment does not take is cleared.
                                    form.setData((current) => ({
                                        ...current,
                                        paymentId,
                                        ...(paymentId === RECEIPT_PAYMENT.cash
                                            ? {
                                                  creditTermDays: null,
                                                  reference: '',
                                              }
                                            : { cashAccount: NO_ACCOUNT }),
                                    }));
                                }}
                            >
                                <option value={RECEIPT_PAYMENT.cash}>
                                    Cash
                                </option>
                                <option value={RECEIPT_PAYMENT.credit}>
                                    Credit
                                </option>
                            </select>
                        </RecordFormField>
                    )}
                    {cash ? (
                        <>
                            <div className="grid gap-2">
                                <LookupCombobox
                                    id="cashAccount"
                                    label="Cash / bank account"
                                    kind="cash-bank-accounts"
                                    branchId={data.branch.id}
                                    value={data.cashAccount.coaNo}
                                    selectedLabel={data.cashAccount.label}
                                    onChange={(option) =>
                                        form.setData(
                                            'cashAccount',
                                            accountFrom(option),
                                        )
                                    }
                                    placeholder="Choose an account"
                                />
                                <InputError message={errors.cashAccount} />
                            </div>
                            {customerField('Customer (optional)', 'None')}
                        </>
                    ) : (
                        <>
                            {customerField('Customer', 'Choose a customer')}
                            <RecordFormField
                                id="creditTermDays"
                                label="Credit term, days"
                                error={errors.creditTermDays}
                            >
                                <Input
                                    id="creditTermDays"
                                    type="number"
                                    min={1}
                                    max={CREDIT_TERM_MAX}
                                    step={1}
                                    value={data.creditTermDays ?? ''}
                                    onChange={(event) =>
                                        form.setData(
                                            'creditTermDays',
                                            numberOrNull(event.target.value),
                                        )
                                    }
                                />
                            </RecordFormField>
                            <RecordFormField
                                id="reference"
                                label="Reference (optional)"
                                error={errors.reference}
                            >
                                <Input
                                    id="reference"
                                    maxLength={REFERENCE_MAX}
                                    value={data.reference}
                                    onChange={(event) =>
                                        form.setData(
                                            'reference',
                                            event.target.value,
                                        )
                                    }
                                />
                            </RecordFormField>
                        </>
                    )}
                    <div className="grid gap-2">
                        <LookupCombobox
                            id="currencyId"
                            label="Currency"
                            kind="currencies"
                            value={
                                data.currency.id === null
                                    ? null
                                    : String(data.currency.id)
                            }
                            selectedLabel={data.currency.label}
                            onChange={(option) =>
                                form.setData('currency', fromOption(option))
                            }
                            placeholder="Choose a currency"
                        />
                        <InputError message={errors.currencyId} />
                    </div>
                    <RecordFormField id="rate" label="Rate" error={errors.rate}>
                        <Input
                            id="rate"
                            type="number"
                            inputMode="decimal"
                            step="any"
                            min={0}
                            value={data.rate ?? ''}
                            onChange={(event) =>
                                form.setData(
                                    'rate',
                                    numberOrNull(event.target.value),
                                )
                            }
                        />
                    </RecordFormField>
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

                <div className="grid gap-3">
                    <Table aria-label="Account lines">
                        <TableHeader>
                            <TableRow>
                                <TableHead>Account</TableHead>
                                <TableHead>Description</TableHead>
                                <TableHead className="w-48">Branch</TableHead>
                                <TableHead className="w-40 text-right">
                                    Amount
                                </TableHead>
                                <TableHead className="w-12">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {data.lines.map((line, index) => {
                                const n = index + 1;

                                return (
                                    <TableRow key={line.key}>
                                        <TableCell className="align-top">
                                            <LookupCombobox
                                                id={`line-${line.key}-account`}
                                                label={`Account, line ${n}`}
                                                kind="coa-accounts"
                                                value={line.account.coaNo}
                                                selectedLabel={
                                                    line.account.label
                                                }
                                                onChange={(option) =>
                                                    setLine(line.key, {
                                                        account:
                                                            accountFrom(option),
                                                    })
                                                }
                                                placeholder="Search accounts"
                                            />
                                            <InputError
                                                message={
                                                    errors[
                                                        `lines.${index}.coaNo`
                                                    ]
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="align-top">
                                            <Label
                                                htmlFor={`line-${line.key}-description`}
                                                className="sr-only"
                                            >
                                                {`Description, line ${n}`}
                                            </Label>
                                            <Input
                                                id={`line-${line.key}-description`}
                                                maxLength={DESCRIPTION_MAX}
                                                value={line.description}
                                                onChange={(event) =>
                                                    setLine(line.key, {
                                                        description:
                                                            event.target.value,
                                                    })
                                                }
                                            />
                                            <InputError
                                                message={
                                                    errors[
                                                        `lines.${index}.description`
                                                    ]
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="align-top">
                                            <LookupCombobox
                                                id={`line-${line.key}-branch`}
                                                label={`Branch, line ${n}`}
                                                kind="branches"
                                                value={
                                                    line.branch.id === null
                                                        ? null
                                                        : String(line.branch.id)
                                                }
                                                selectedLabel={
                                                    line.branch.label
                                                }
                                                onChange={(option) =>
                                                    setLine(line.key, {
                                                        branch: fromOption(
                                                            option,
                                                        ),
                                                    })
                                                }
                                                placeholder="Branch"
                                            />
                                            <InputError
                                                message={
                                                    errors[
                                                        `lines.${index}.branchId`
                                                    ]
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="align-top">
                                            <Label
                                                htmlFor={`line-${line.key}-amount`}
                                                className="sr-only"
                                            >
                                                {`Amount, line ${n}`}
                                            </Label>
                                            <Input
                                                id={`line-${line.key}-amount`}
                                                type="number"
                                                inputMode="decimal"
                                                step="0.0001"
                                                min={0}
                                                className="text-right"
                                                value={line.amount ?? ''}
                                                onChange={(event) =>
                                                    setLine(line.key, {
                                                        amount: numberOrNull(
                                                            event.target.value,
                                                        ),
                                                    })
                                                }
                                            />
                                            <InputError
                                                message={
                                                    errors[
                                                        `lines.${index}.amount`
                                                    ]
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="align-top">
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                aria-label={`Remove line ${n}`}
                                                disabled={
                                                    data.lines.length === 1
                                                }
                                                onClick={() =>
                                                    form.setData(
                                                        'lines',
                                                        data.lines.filter(
                                                            (l) =>
                                                                l.key !==
                                                                line.key,
                                                        ),
                                                    )
                                                }
                                            >
                                                <Trash2
                                                    className="size-4"
                                                    aria-hidden
                                                />
                                            </Button>
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                    <InputError message={errors.lines} />
                    <div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                form.setData('lines', [
                                    ...data.lines,
                                    // A new line starts at the receipt's branch.
                                    emptyLine(data.branch),
                                ])
                            }
                        >
                            <Plus className="size-4" aria-hidden />
                            Add line
                        </Button>
                    </div>
                </div>
            </RecordForm>
        </>
    );
}
