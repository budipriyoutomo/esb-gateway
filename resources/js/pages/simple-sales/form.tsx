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
import {
    index as indexRoute,
    show as showRoute,
    store as storeRoute,
    update as updateRoute,
} from '@/routes/simple-sales';
import type { SimpleSale, SimpleSaleCost, SimpleSaleLine } from '@/types/sales';
import { SIMPLE_SALE_PAYMENT } from '@/types/sales';

type Option = { id: number; name: string };

type Props = {
    sale: SimpleSale | null;
    types: Option[];
    payments: Option[];
};

/** A picked record: an id, or an account number for accounts. */
type Picked<T extends number | string = number> = {
    id: T | null;
    label: string | null;
};

type Line = {
    key: number;
    /** The ERP's row this one replaces. */
    id: number | null;
    product: Picked;
    qty: number | null;
    price: number | null;
    discount: number | null;
    discountPercent: number | null;
    tax: Picked;
    luxury: boolean;
    notes: string;
};

type Cost = {
    key: number;
    id: number | null;
    account: Picked<string>;
    amount: number | null;
    notes: string;
};

type FormData = {
    typeId: number;
    paymentId: number;
    date: string;
    branch: Picked;
    location: Picked;
    customer: Picked;
    customerBranch: Picked;
    customerAddress: string;
    salesRep: Picked;
    currency: Picked;
    rate: number | null;
    dueDays: number | null;
    cashAccount: Picked<string>;
    vatInvoiceNumber: string;
    externalNumber: string;
    footNote: string;
    notes: string;
    lines: Line[];
    costs: Cost[];
};

/** Mirrors SaveSimpleSaleRequest. */
const NOTES_MAX = 1000;
const ADDRESS_MAX = 200;
const LINE_NOTES_MAX = 100;
const COST_NOTES_MAX = 200;

const NONE: Picked = { id: null, label: null };
const NO_ACCOUNT: Picked<string> = { id: null, label: null };

let nextKey = 0;

function key(): number {
    nextKey += 1;

    return nextKey;
}

function emptyLine(): Line {
    return {
        key: key(),
        id: null,
        product: NONE,
        qty: null,
        price: null,
        discount: null,
        discountPercent: null,
        tax: NONE,
        luxury: false,
        notes: '',
    };
}

function emptyCost(): Cost {
    return {
        key: key(),
        id: null,
        account: NO_ACCOUNT,
        amount: null,
        notes: '',
    };
}

function picked(id: number | null, label: string | null): Picked {
    return id === null ? NONE : { id, label };
}

function lineFrom(line: SimpleSaleLine): Line {
    return {
        key: key(),
        id: line.id,
        product: picked(
            line.productDetailId,
            line.productName ?? line.productCode,
        ),
        qty: line.qty,
        price: line.price,
        discount: line.discount,
        discountPercent: line.discountPercent,
        tax: picked(line.taxId, line.taxName),
        luxury: line.luxury === true,
        notes: line.notes ?? '',
    };
}

function costFrom(cost: SimpleSaleCost): Cost {
    return {
        key: key(),
        id: cost.id,
        account: {
            id: cost.accountNumber,
            label: cost.accountName ?? cost.accountNumber,
        },
        amount: cost.amount,
        notes: cost.notes ?? '',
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

function accountFromOption(option: LookupOption | null): Picked<string> {
    return option === null
        ? NO_ACCOUNT
        : { id: option.value, label: option.label };
}

function initial(sale: SimpleSale | null): FormData {
    if (sale === null) {
        return {
            typeId: 1,
            paymentId: SIMPLE_SALE_PAYMENT.credit,
            date: '',
            branch: NONE,
            location: NONE,
            customer: NONE,
            customerBranch: NONE,
            customerAddress: '',
            salesRep: NONE,
            currency: NONE,
            rate: 1,
            dueDays: null,
            cashAccount: NO_ACCOUNT,
            vatInvoiceNumber: '',
            externalNumber: '',
            footNote: '',
            notes: '',
            lines: [emptyLine()],
            costs: [],
        };
    }

    const lines = sale.lines.map(lineFrom);

    return {
        typeId: sale.typeId ?? 1,
        paymentId: sale.paymentId ?? SIMPLE_SALE_PAYMENT.credit,
        date: day(sale.date),
        branch: picked(sale.branchId, sale.branchName),
        location: picked(sale.locationId, sale.locationName),
        customer: picked(sale.customerId, sale.customerName),
        customerBranch: picked(sale.customerBranchId, sale.customerBranchName),
        customerAddress: sale.customerAddress ?? '',
        salesRep: picked(sale.salesRepId, sale.salesRepName),
        currency: picked(sale.currencyId, sale.currencySign),
        rate: sale.rate,
        dueDays: sale.dueDays,
        cashAccount:
            sale.cashAccountNumber === null
                ? NO_ACCOUNT
                : {
                      id: sale.cashAccountNumber,
                      label: sale.cashAccountName ?? sale.cashAccountNumber,
                  },
        vatInvoiceNumber: sale.vatInvoiceNumber ?? '',
        externalNumber: sale.externalNumber ?? '',
        footNote: sale.footNote ?? '',
        notes: sale.notes ?? '',
        lines: lines.length > 0 ? lines : [emptyLine()],
        costs: sale.costs.map(costFrom),
    };
}

function isCash(data: FormData): boolean {
    return data.paymentId === SIMPLE_SALE_PAYMENT.cash;
}

/** What the server's SaveSimpleSaleRequest takes. No totals: the ERP's. */
function payload(data: FormData) {
    return {
        typeId: data.typeId,
        paymentId: data.paymentId,
        date: data.date,
        branchId: data.branch.id,
        locationId: data.location.id,
        customerId: data.customer.id,
        customerBranchId: data.customerBranch.id,
        customerAddress: data.customerAddress,
        salesRepId: data.salesRep.id,
        currencyId: data.currency.id,
        rate: data.rate,
        dueDays: data.dueDays,
        cashAccount: isCash(data) ? data.cashAccount.id : null,
        vatInvoiceNumber: data.vatInvoiceNumber,
        externalNumber: data.externalNumber,
        footNote: data.footNote,
        notes: data.notes,
        lines: data.lines.map((line) => ({
            id: line.id,
            productDetailId: line.product.id,
            qty: line.qty,
            price: line.price,
            discount: line.discount,
            discountPercent: line.discountPercent,
            taxId: line.tax.id,
            luxury: line.luxury,
            notes: line.notes,
        })),
        costs: data.costs.map((cost) => ({
            id: cost.id,
            accountNumber: cost.account.id,
            amount: cost.amount,
            notes: cost.notes,
        })),
    };
}

/** A number input's value: '' is "not given". */
function numberOrNull(value: string): number | null {
    return value === '' ? null : Number(value);
}

function NumberField({
    id,
    label,
    value,
    onChange,
    error,
    srOnly = false,
    step = '0.0001',
}: {
    id: string;
    label: string;
    value: number | null;
    onChange: (value: number | null) => void;
    error?: string;
    srOnly?: boolean;
    step?: string;
}) {
    return (
        <div className="grid gap-1.5">
            <Label htmlFor={id} className={srOnly ? 'sr-only' : undefined}>
                {label}
            </Label>
            <Input
                id={id}
                type="number"
                inputMode="decimal"
                step={step}
                min={0}
                className="text-right"
                value={value ?? ''}
                onChange={(event) => onChange(numberOrNull(event.target.value))}
            />
            <InputError message={error} />
        </div>
    );
}

function Choice({
    name,
    legend,
    options,
    value,
    onChange,
    error,
}: {
    name: string;
    legend: string;
    options: Option[];
    value: number;
    onChange: (value: number) => void;
    error?: string;
}) {
    return (
        <fieldset className="grid gap-2">
            <legend className="text-sm font-medium">{legend}</legend>
            <div className="flex flex-wrap gap-4">
                {options.map((option) => {
                    const id = `${name}-${option.id}`;

                    return (
                        <div key={id} className="flex items-center gap-2">
                            <input
                                id={id}
                                type="radio"
                                name={name}
                                className="size-4"
                                checked={value === option.id}
                                onChange={() => onChange(option.id)}
                            />
                            <Label htmlFor={id}>{option.name}</Label>
                        </div>
                    );
                })}
            </div>
            <InputError message={error} />
        </fieldset>
    );
}

function TextField({
    id,
    label,
    value,
    onChange,
    maxLength,
    error,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    maxLength: number;
    error?: string;
}) {
    return (
        <RecordFormField id={id} label={label} error={error}>
            <Input
                id={id}
                maxLength={maxLength}
                value={value}
                onChange={(event) => onChange(event.target.value)}
            />
        </RecordFormField>
    );
}

/**
 * Create or edit a simple sale ([ESB-060], S3): goods or services sold to a
 * customer from a branch's location, paid in cash (into a cash or bank
 * account) or on credit. The ERP prices nothing here and computes the line
 * totals, taxes and the sale total itself from what is sent; it also checks
 * the customer, the stock, the accounts and the period, and its refusals
 * come back on the fields they name. The VAT facility data is not edited
 * here; an edit keeps the sale's own.
 */
export default function SimpleSaleForm({ sale, types, payments }: Props) {
    const form = useForm<FormData>(initial(sale));
    const errors = form.errors as Record<string, string | undefined>;
    const { data } = form;
    const title = sale ? `Edit ${sale.number}` : 'New simple sale';
    const backHref = sale ? showRoute(sale.number).url : indexRoute().url;
    const noBranch = data.branch.id === null;

    function setLine(lineKey: number, changes: Partial<Line>) {
        form.setData(
            'lines',
            data.lines.map((line) =>
                line.key === lineKey ? { ...line, ...changes } : line,
            ),
        );
    }

    function setCost(costKey: number, changes: Partial<Cost>) {
        form.setData(
            'costs',
            data.costs.map((cost) =>
                cost.key === costKey ? { ...cost, ...changes } : cost,
            ),
        );
    }

    function pickCustomer(option: LookupOption | null) {
        const address = option?.meta.address;
        const due = option?.meta.paymentDueDays;

        form.setData({
            ...data,
            customer: fromOption(option),
            // Branches belong to a customer.
            customerBranch: NONE,
            // The customer's own address and terms, unless already given.
            customerAddress:
                data.customerAddress === '' && typeof address === 'string'
                    ? address
                    : data.customerAddress,
            dueDays:
                data.dueDays === null && typeof due === 'number'
                    ? due
                    : data.dueDays,
        });
    }

    function submit() {
        form.transform((current) => payload(current));

        if (sale) {
            form.put(updateRoute(sale.number).url);
        } else {
            form.post(storeRoute().url);
        }
    }

    return (
        <>
            <Head title={title} />

            <RecordForm
                title={title}
                description="Saved in the ERP straight away; it still has to be authorized there. The ERP computes the totals and taxes."
                back={{
                    href: backHref,
                    label: sale ? sale.number : 'Simple sales',
                }}
                cancelHref={backHref}
                submitLabel={sale ? 'Save changes' : 'Create sale'}
                onSubmit={submit}
                processing={form.processing}
                isDirty={form.isDirty}
                formError={errors.form}
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <Choice
                        name="type"
                        legend="Sells"
                        options={types}
                        value={data.typeId}
                        onChange={(typeId) => form.setData('typeId', typeId)}
                        error={errors.typeId}
                    />
                    <Choice
                        name="payment"
                        legend="Payment"
                        options={payments}
                        value={data.paymentId}
                        onChange={(paymentId) =>
                            form.setData('paymentId', paymentId)
                        }
                        error={errors.paymentId}
                    />
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    <RecordFormField id="date" label="Date" error={errors.date}>
                        <Input
                            id="date"
                            type="date"
                            required
                            value={data.date}
                            onChange={(event) =>
                                form.setData('date', event.target.value)
                            }
                        />
                    </RecordFormField>
                    <div className="grid gap-1.5">
                        <LookupCombobox
                            id="branch"
                            label="Branch"
                            kind="branches"
                            value={
                                data.branch.id === null
                                    ? null
                                    : String(data.branch.id)
                            }
                            selectedLabel={data.branch.label}
                            onChange={(option) =>
                                form.setData({
                                    ...data,
                                    branch: fromOption(option),
                                    // Locations and cash accounts belong to a branch.
                                    location: NONE,
                                    cashAccount: NO_ACCOUNT,
                                })
                            }
                            placeholder="Search branches"
                        />
                        <InputError message={errors.branchId} />
                    </div>
                    <div className="grid gap-1.5">
                        <LookupCombobox
                            id="location"
                            label="Location"
                            kind="locations"
                            branchId={data.branch.id}
                            value={
                                data.location.id === null
                                    ? null
                                    : String(data.location.id)
                            }
                            selectedLabel={data.location.label}
                            onChange={(option) =>
                                form.setData('location', fromOption(option))
                            }
                            disabled={noBranch}
                            placeholder={
                                noBranch
                                    ? 'Choose a branch first'
                                    : 'Where the goods leave from'
                            }
                        />
                        <InputError message={errors.locationId} />
                    </div>
                    {isCash(data) && (
                        <div className="grid gap-1.5">
                            <LookupCombobox
                                id="cash-account"
                                label="Cash account"
                                kind="cash-bank-accounts"
                                branchId={data.branch.id}
                                value={data.cashAccount.id}
                                selectedLabel={data.cashAccount.label}
                                onChange={(option) =>
                                    form.setData(
                                        'cashAccount',
                                        accountFromOption(option),
                                    )
                                }
                                disabled={noBranch}
                                placeholder={
                                    noBranch
                                        ? 'Choose a branch first'
                                        : 'Where the payment goes'
                                }
                            />
                            <InputError message={errors.cashAccount} />
                        </div>
                    )}
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <LookupCombobox
                            id="customer"
                            label="Customer"
                            kind="customers"
                            value={
                                data.customer.id === null
                                    ? null
                                    : String(data.customer.id)
                            }
                            selectedLabel={data.customer.label}
                            onChange={pickCustomer}
                            placeholder="Search customers"
                        />
                        <InputError message={errors.customerId} />
                    </div>
                    <div className="grid gap-1.5">
                        <LookupCombobox
                            id="customer-branch"
                            label="Customer branch"
                            kind="customer-branches"
                            customerId={data.customer.id}
                            value={
                                data.customerBranch.id === null
                                    ? null
                                    : String(data.customerBranch.id)
                            }
                            selectedLabel={data.customerBranch.label}
                            onChange={(option) =>
                                form.setData(
                                    'customerBranch',
                                    fromOption(option),
                                )
                            }
                            placeholder="Optional"
                        />
                        <InputError message={errors.customerBranchId} />
                    </div>
                    <TextField
                        id="customer-address"
                        label="Customer address"
                        value={data.customerAddress}
                        onChange={(value) =>
                            form.setData('customerAddress', value)
                        }
                        maxLength={ADDRESS_MAX}
                        error={errors.customerAddress}
                    />
                    <div className="grid gap-1.5">
                        <LookupCombobox
                            id="sales-rep"
                            label="Sales representative"
                            kind="sales-representatives"
                            value={
                                data.salesRep.id === null
                                    ? null
                                    : String(data.salesRep.id)
                            }
                            selectedLabel={data.salesRep.label}
                            onChange={(option) =>
                                form.setData('salesRep', fromOption(option))
                            }
                            placeholder="Optional"
                        />
                        <InputError message={errors.salesRepId} />
                    </div>
                </div>

                <div className="grid gap-4 sm:grid-cols-3">
                    <div className="grid gap-1.5">
                        <LookupCombobox
                            id="currency"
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
                            placeholder="Search currencies"
                        />
                        <InputError message={errors.currencyId} />
                    </div>
                    <NumberField
                        id="rate"
                        label="Rate"
                        value={data.rate}
                        onChange={(rate) => form.setData('rate', rate)}
                        error={errors.rate}
                    />
                    <NumberField
                        id="due-days"
                        label="Due (days)"
                        step="1"
                        value={data.dueDays}
                        onChange={(dueDays) => form.setData('dueDays', dueDays)}
                        error={errors.dueDays}
                    />
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    <TextField
                        id="vat-invoice"
                        label="VAT invoice number"
                        value={data.vatInvoiceNumber}
                        onChange={(value) =>
                            form.setData('vatInvoiceNumber', value)
                        }
                        maxLength={64}
                        error={errors.vatInvoiceNumber}
                    />
                    <TextField
                        id="external-number"
                        label="External number"
                        value={data.externalNumber}
                        onChange={(value) =>
                            form.setData('externalNumber', value)
                        }
                        maxLength={100}
                        error={errors.externalNumber}
                    />
                    <TextField
                        id="notes"
                        label="Notes"
                        value={data.notes}
                        onChange={(value) => form.setData('notes', value)}
                        maxLength={NOTES_MAX}
                        error={errors.notes}
                    />
                    <TextField
                        id="foot-note"
                        label="Foot note"
                        value={data.footNote}
                        onChange={(value) => form.setData('footNote', value)}
                        maxLength={NOTES_MAX}
                        error={errors.footNote}
                    />
                </div>

                <LinesTable
                    lines={data.lines}
                    errors={errors}
                    onChange={setLine}
                    onRemove={(lineKey) =>
                        form.setData(
                            'lines',
                            data.lines.filter((line) => line.key !== lineKey),
                        )
                    }
                    onAdd={() =>
                        form.setData('lines', [...data.lines, emptyLine()])
                    }
                />

                <CostsTable
                    costs={data.costs}
                    errors={errors}
                    onChange={setCost}
                    onRemove={(costKey) =>
                        form.setData(
                            'costs',
                            data.costs.filter((cost) => cost.key !== costKey),
                        )
                    }
                    onAdd={() =>
                        form.setData('costs', [...data.costs, emptyCost()])
                    }
                />
            </RecordForm>
        </>
    );
}

function LinesTable({
    lines,
    errors,
    onChange,
    onRemove,
    onAdd,
}: {
    lines: Line[];
    errors: Record<string, string | undefined>;
    onChange: (key: number, changes: Partial<Line>) => void;
    onRemove: (key: number) => void;
    onAdd: () => void;
}) {
    return (
        <section className="grid gap-3" aria-labelledby="lines-heading">
            <h2 id="lines-heading" className="text-base font-semibold">
                Items
            </h2>
            <div className="overflow-x-auto">
                <Table aria-label="Items">
                    <TableHeader>
                        <TableRow>
                            <TableHead className="min-w-56">Product</TableHead>
                            <TableHead className="w-28 text-right">
                                Qty
                            </TableHead>
                            <TableHead className="w-36 text-right">
                                Price
                            </TableHead>
                            <TableHead className="w-32 text-right">
                                Discount
                            </TableHead>
                            <TableHead className="w-24 text-right">
                                Discount %
                            </TableHead>
                            <TableHead className="min-w-44">Tax</TableHead>
                            <TableHead className="w-20">Luxury</TableHead>
                            <TableHead className="min-w-40">Notes</TableHead>
                            <TableHead className="w-12">
                                <span className="sr-only">Actions</span>
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {lines.map((line, index) => {
                            const n = index + 1;
                            const error = (field: string) =>
                                errors[`lines.${index}.${field}`];

                            return (
                                <TableRow key={line.key}>
                                    <TableCell className="align-top">
                                        <LookupCombobox
                                            id={`item-${line.key}-product`}
                                            label={`Product, item ${n}`}
                                            kind="product-details"
                                            value={
                                                line.product.id === null
                                                    ? null
                                                    : String(line.product.id)
                                            }
                                            selectedLabel={line.product.label}
                                            onChange={(option) =>
                                                onChange(line.key, {
                                                    product: fromOption(option),
                                                })
                                            }
                                            placeholder="Search products"
                                        />
                                        <InputError
                                            message={error('productDetailId')}
                                        />
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <NumberField
                                            id={`item-${line.key}-qty`}
                                            label={`Qty, item ${n}`}
                                            srOnly
                                            value={line.qty}
                                            onChange={(qty) =>
                                                onChange(line.key, { qty })
                                            }
                                            error={error('qty')}
                                        />
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <NumberField
                                            id={`item-${line.key}-price`}
                                            label={`Price, item ${n}`}
                                            srOnly
                                            value={line.price}
                                            onChange={(price) =>
                                                onChange(line.key, { price })
                                            }
                                            error={error('price')}
                                        />
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <NumberField
                                            id={`item-${line.key}-discount`}
                                            label={`Discount, item ${n}`}
                                            srOnly
                                            value={line.discount}
                                            onChange={(discount) =>
                                                onChange(line.key, { discount })
                                            }
                                            error={error('discount')}
                                        />
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <NumberField
                                            id={`item-${line.key}-discount-percent`}
                                            label={`Discount %, item ${n}`}
                                            srOnly
                                            value={line.discountPercent}
                                            onChange={(discountPercent) =>
                                                onChange(line.key, {
                                                    discountPercent,
                                                })
                                            }
                                            error={error('discountPercent')}
                                        />
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <LookupCombobox
                                            id={`item-${line.key}-tax`}
                                            label={`Tax, item ${n}`}
                                            kind="taxes"
                                            value={
                                                line.tax.id === null
                                                    ? null
                                                    : String(line.tax.id)
                                            }
                                            selectedLabel={line.tax.label}
                                            onChange={(option) =>
                                                onChange(line.key, {
                                                    tax: fromOption(option),
                                                })
                                            }
                                            placeholder="No tax"
                                        />
                                        <InputError message={error('taxId')} />
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <div className="flex h-9 items-center">
                                            <input
                                                id={`item-${line.key}-luxury`}
                                                type="checkbox"
                                                className="size-4"
                                                checked={line.luxury}
                                                onChange={(event) =>
                                                    onChange(line.key, {
                                                        luxury: event.target
                                                            .checked,
                                                    })
                                                }
                                            />
                                            <Label
                                                htmlFor={`item-${line.key}-luxury`}
                                                className="sr-only"
                                            >
                                                {`Luxury, item ${n}`}
                                            </Label>
                                        </div>
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <Label
                                            htmlFor={`item-${line.key}-notes`}
                                            className="sr-only"
                                        >
                                            {`Notes, item ${n}`}
                                        </Label>
                                        <Input
                                            id={`item-${line.key}-notes`}
                                            maxLength={LINE_NOTES_MAX}
                                            value={line.notes}
                                            onChange={(event) =>
                                                onChange(line.key, {
                                                    notes: event.target.value,
                                                })
                                            }
                                        />
                                        <InputError message={error('notes')} />
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            aria-label={`Remove item ${n}`}
                                            disabled={lines.length <= 1}
                                            onClick={() => onRemove(line.key)}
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
            </div>
            <InputError message={errors.lines} />
            <div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={onAdd}
                >
                    <Plus className="size-4" aria-hidden />
                    Add item
                </Button>
            </div>
        </section>
    );
}

function CostsTable({
    costs,
    errors,
    onChange,
    onRemove,
    onAdd,
}: {
    costs: Cost[];
    errors: Record<string, string | undefined>;
    onChange: (key: number, changes: Partial<Cost>) => void;
    onRemove: (key: number) => void;
    onAdd: () => void;
}) {
    return (
        <section className="grid gap-3" aria-labelledby="costs-heading">
            <h2 id="costs-heading" className="text-base font-semibold">
                Additional costs
            </h2>
            {costs.length > 0 && (
                <Table aria-label="Additional costs">
                    <TableHeader>
                        <TableRow>
                            <TableHead className="min-w-56">Account</TableHead>
                            <TableHead className="w-40 text-right">
                                Amount
                            </TableHead>
                            <TableHead>Notes</TableHead>
                            <TableHead className="w-12">
                                <span className="sr-only">Actions</span>
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {costs.map((cost, index) => {
                            const n = index + 1;
                            const error = (field: string) =>
                                errors[`costs.${index}.${field}`];

                            return (
                                <TableRow key={cost.key}>
                                    <TableCell className="align-top">
                                        <LookupCombobox
                                            id={`cost-${cost.key}-account`}
                                            label={`Account, cost ${n}`}
                                            kind="coa-accounts"
                                            value={cost.account.id}
                                            selectedLabel={cost.account.label}
                                            onChange={(option) =>
                                                onChange(cost.key, {
                                                    account:
                                                        accountFromOption(
                                                            option,
                                                        ),
                                                })
                                            }
                                            placeholder="Search accounts"
                                        />
                                        <InputError
                                            message={error('accountNumber')}
                                        />
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <NumberField
                                            id={`cost-${cost.key}-amount`}
                                            label={`Amount, cost ${n}`}
                                            srOnly
                                            value={cost.amount}
                                            onChange={(amount) =>
                                                onChange(cost.key, { amount })
                                            }
                                            error={error('amount')}
                                        />
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <Label
                                            htmlFor={`cost-${cost.key}-notes`}
                                            className="sr-only"
                                        >
                                            {`Notes, cost ${n}`}
                                        </Label>
                                        <Input
                                            id={`cost-${cost.key}-notes`}
                                            maxLength={COST_NOTES_MAX}
                                            value={cost.notes}
                                            onChange={(event) =>
                                                onChange(cost.key, {
                                                    notes: event.target.value,
                                                })
                                            }
                                        />
                                        <InputError message={error('notes')} />
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            aria-label={`Remove cost ${n}`}
                                            onClick={() => onRemove(cost.key)}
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
            )}
            <InputError message={errors.costs} />
            <div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={onAdd}
                >
                    <Plus className="size-4" aria-hidden />
                    Add cost
                </Button>
            </div>
        </section>
    );
}
