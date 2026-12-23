import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { ClosingMappingNav } from '@/components/closing-mapping-nav';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import InputError from '@/components/input-error';
import { LookupCombobox } from '@/components/lookup-combobox';
import { PageHeader } from '@/components/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { destroy, update } from '@/routes/closing-mappings/payments';
import { index as closingRecapsIndex } from '@/routes/closing-recaps';
import type { ClosingPaymentMapping } from '@/types/closing';

type MethodRow = {
    paymentMethod: string;
    recaps: number;
    /** The default, for every outlet without an account of its own. */
    mapping: ClosingPaymentMapping | null;
    /** ADR-042: accounts that apply to one outlet only. */
    outletMappings: ClosingPaymentMapping[];
};

type Outlet = { code: string; name: string | null };

type Props = {
    canManage: boolean;
    payments: MethodRow[];
    outlets: Outlet[];
};

/** One table row: a method's default, or its account at one outlet. */
type TableRow = {
    method: MethodRow;
    outletCode: string | null;
    mapping: ClosingPaymentMapping | null;
};

/** What the dialog edits; `outletCode: undefined` asks for an outlet. */
type Editing = {
    method: MethodRow;
    outletCode: string | null | undefined;
    mapping: ClosingPaymentMapping | null;
};

const SELECT_CLASS =
    'border-input bg-background h-9 w-full rounded-md border px-2 text-sm';

/**
 * The POS names a payment method freely (slashes, #, ? and all), and
 * Wayfinder puts route parameters in the path as they are: the name is
 * encoded here so it stays one path segment.
 */
const methodParam = (paymentMethod: string) =>
    encodeURIComponent(paymentMethod);

const accountLabel = (mapping: ClosingPaymentMapping) =>
    mapping.coaName ? `${mapping.coaNo} · ${mapping.coaName}` : mapping.coaNo;

const outletLabel = (outlet: Outlet) =>
    outlet.name ? `${outlet.code} · ${outlet.name}` : outlet.code;

const scopeName = (method: string, outletCode: string | null) =>
    outletCode ? `${method} at ${outletCode}` : method;

/**
 * The ERP account and merchant discount rate of each POS payment method
 * (ADR-032, P30). sync-api sends only the method's name; Push Sales needs
 * the account. A method may book to a different account per outlet
 * (ADR-042): the outlet's own account comes first, the default otherwise.
 */
export default function ClosingPaymentMappings({
    canManage,
    payments,
    outlets,
}: Props) {
    const [editing, setEditing] = useState<Editing | null>(null);
    const outletNames = new Map(outlets.map((o) => [o.code, o.name]));

    const rows: TableRow[] = payments.flatMap((method) => [
        { method, outletCode: null, mapping: method.mapping },
        ...method.outletMappings.map((mapping) => ({
            method,
            outletCode: mapping.outletCode,
            mapping,
        })),
    ]);

    const columns: DataTableColumn<TableRow>[] = [
        {
            key: 'method',
            header: 'Payment method',
            cell: (row) =>
                row.outletCode === null ? (
                    <span className="font-medium">
                        {row.method.paymentMethod}
                    </span>
                ) : (
                    <span className="text-muted-foreground pl-4">
                        ↳ {row.method.paymentMethod}
                    </span>
                ),
        },
        {
            key: 'outlet',
            header: 'Outlet',
            cell: (row) => {
                if (row.outletCode === null) {
                    return (
                        <span className="text-muted-foreground">
                            All outlets
                        </span>
                    );
                }

                const name = outletNames.get(row.outletCode);

                return name ? `${row.outletCode} · ${name}` : row.outletCode;
            },
        },
        {
            key: 'recaps',
            header: 'Recaps',
            align: 'right',
            cell: (row) => (row.outletCode === null ? row.method.recaps : ''),
        },
        {
            key: 'account',
            header: 'ERP account',
            cell: (row) => {
                if (row.mapping) return accountLabel(row.mapping);

                // Outlets with their own account are covered; the rest wait.
                return row.method.outletMappings.length > 0 ? (
                    <Badge variant="secondary">No default</Badge>
                ) : (
                    <Badge variant="destructive">Not mapped</Badge>
                );
            },
        },
        {
            key: 'rate',
            header: 'Merchant discount rate',
            align: 'right',
            cell: (row) =>
                row.mapping ? `${row.mapping.merchantDiscountRate}%` : '—',
        },
    ];

    if (canManage) {
        columns.push({
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            label: 'Actions',
            align: 'right',
            cell: (row) => {
                const name = scopeName(
                    row.method.paymentMethod,
                    row.outletCode,
                );

                return (
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button
                            size="sm"
                            variant="outline"
                            aria-label={`${row.mapping ? 'Edit' : 'Map'} ${name}`}
                            onClick={() => {
                                setEditing({
                                    method: row.method,
                                    outletCode: row.outletCode,
                                    mapping: row.mapping,
                                });
                            }}
                        >
                            {row.mapping ? 'Edit' : 'Map'}
                        </Button>
                        {row.outletCode === null && (
                            <Button
                                size="sm"
                                variant="outline"
                                aria-label={`Add outlet account for ${row.method.paymentMethod}`}
                                onClick={() => {
                                    setEditing({
                                        method: row.method,
                                        outletCode: undefined,
                                        mapping: null,
                                    });
                                }}
                            >
                                Add outlet
                            </Button>
                        )}
                        {row.mapping && (
                            <Button
                                size="sm"
                                variant="ghost"
                                aria-label={`Remove the mapping of ${name}`}
                                onClick={() => {
                                    if (
                                        window.confirm(
                                            row.outletCode === null
                                                ? `Remove the default mapping of ${name}? Outlets without their own account cannot prepare sales until it is mapped again.`
                                                : `Remove the account of ${name}? That outlet falls back to the default.`,
                                        )
                                    ) {
                                        router.delete(
                                            destroy(
                                                methodParam(
                                                    row.method.paymentMethod,
                                                ),
                                                row.outletCode === null
                                                    ? undefined
                                                    : {
                                                          query: {
                                                              outlet: row.outletCode,
                                                          },
                                                      },
                                            ).url,
                                            { preserveScroll: true },
                                        );
                                    }
                                }}
                            >
                                Remove
                            </Button>
                        )}
                    </div>
                );
            },
        });
    }

    return (
        <>
            <Head title="Closing mappings · Payment methods" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="Closing mappings"
                    description="The ERP account and merchant discount rate for each payment method the POS names. An outlet can have its own account (Cash → that outlet's cash); every other outlet uses the default."
                    back={{
                        href: closingRecapsIndex(),
                        label: 'Closing recaps',
                    }}
                />

                <ClosingMappingNav current="payments" />

                <DataTable
                    caption="Payment mappings"
                    columns={columns}
                    rows={rows}
                    rowKey={(row) =>
                        `${row.method.paymentMethod}|${row.outletCode ?? ''}`
                    }
                    empty="No payment methods yet. They appear once sync-api sends payments."
                />
            </div>

            {editing && (
                <PaymentDialog
                    editing={editing}
                    outlets={outlets.filter(
                        (outlet) =>
                            !editing.method.outletMappings.some(
                                (m) => m.outletCode === outlet.code,
                            ),
                    )}
                    onClose={() => {
                        setEditing(null);
                    }}
                />
            )}
        </>
    );
}

function PaymentDialog({
    editing,
    outlets,
    onClose,
}: {
    editing: Editing;
    /** The outlets without an account of their own for this method. */
    outlets: Outlet[];
    onClose: () => void;
}) {
    const { method, mapping } = editing;
    const choosing = editing.outletCode === undefined;
    const form = useForm({
        outletCode: editing.outletCode ?? '',
        coaNo: mapping?.coaNo ?? '',
        coaName: mapping?.coaName ?? '',
        merchantDiscountRate: mapping?.merchantDiscountRate ?? '0',
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            outletCode: data.outletCode === '' ? null : data.outletCode,
        }));
        form.put(update(methodParam(method.paymentMethod)).url, {
            preserveScroll: true,
            onSuccess: onClose,
        });
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
        >
            <DialogContent>
                <form onSubmit={submit} noValidate>
                    <DialogHeader>
                        <DialogTitle>
                            {choosing
                                ? `Add an outlet account for ${method.paymentMethod}`
                                : `Map payment method ${scopeName(method.paymentMethod, editing.outletCode ?? null)}`}
                        </DialogTitle>
                        <DialogDescription>
                            {editing.outletCode === null
                                ? 'The default account: every outlet without an account of its own books this method here in Push Sales.'
                                : "The account this outlet's payments of this method are booked to in Push Sales, instead of the default."}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 py-4">
                        {choosing && (
                            <div className="grid gap-2">
                                <Label htmlFor="payment-outlet">Outlet</Label>
                                <select
                                    id="payment-outlet"
                                    className={SELECT_CLASS}
                                    value={form.data.outletCode}
                                    onChange={(event) => {
                                        form.setData(
                                            'outletCode',
                                            event.target.value,
                                        );
                                    }}
                                >
                                    <option value="">Choose an outlet</option>
                                    {outlets.map((outlet) => (
                                        <option
                                            key={outlet.code}
                                            value={outlet.code}
                                        >
                                            {outletLabel(outlet)}
                                        </option>
                                    ))}
                                </select>
                                <InputError message={form.errors.outletCode} />
                            </div>
                        )}

                        <div className="grid gap-2">
                            <LookupCombobox
                                id="payment-account"
                                label="ERP account"
                                kind="coa-accounts"
                                value={
                                    form.data.coaNo === ''
                                        ? null
                                        : form.data.coaNo
                                }
                                selectedLabel={
                                    form.data.coaNo === ''
                                        ? null
                                        : form.data.coaName
                                          ? `${form.data.coaNo} · ${form.data.coaName}`
                                          : form.data.coaNo
                                }
                                onChange={(option) => {
                                    form.setData((data) => ({
                                        ...data,
                                        coaNo: option?.value ?? '',
                                        coaName: option?.label ?? '',
                                    }));
                                }}
                                placeholder="Search accounts"
                            />
                            <InputError
                                message={
                                    form.errors.coaNo ?? form.errors.coaName
                                }
                            />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="payment-rate">
                                Merchant discount rate (%)
                            </Label>
                            <Input
                                id="payment-rate"
                                inputMode="decimal"
                                value={form.data.merchantDiscountRate}
                                onChange={(event) => {
                                    form.setData(
                                        'merchantDiscountRate',
                                        event.target.value,
                                    );
                                }}
                            />
                            <InputError
                                message={form.errors.merchantDiscountRate}
                            />
                        </div>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            disabled={
                                form.processing ||
                                (choosing && form.data.outletCode === '')
                            }
                        >
                            Save
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
