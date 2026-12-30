import { Head, Link } from '@inertiajs/react';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { FilterBar } from '@/components/filter-bar';
import { PageHeader } from '@/components/page-header';
import { PosMasterNav } from '@/components/pos-master-nav';
import { SelectFilterField } from '@/components/select-filter-field';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useFilterForm } from '@/hooks/use-filter-form';
import { payments as accountMappings } from '@/routes/closing-mappings';
import { payments as paymentsRoute } from '@/routes/pos-masters';
import { create, names } from '@/routes/pos-masters/payments';
import type { PosPaymentRow, PosPaymentState } from '@/types/pos-master';

type Props = {
    canAdd: boolean;
    filters: Record<string, string>;
    counts: Record<PosPaymentState, number>;
    payments: PosPaymentRow[];
};

const STATE_LABELS: Record<PosPaymentState, string> = {
    new: 'No ERP account',
    unnamed: 'No ESB name',
    mapped: 'Mapped',
};

/**
 * The payment methods the POS sent in closing recaps, and the ERP account
 * Push Sales books each to (ADR-045). The ESB cannot be given new ones.
 */
export default function PosMasterPayments({
    canAdd,
    filters,
    counts,
    payments,
}: Props) {
    const form = useFilterForm(paymentsRoute().url, filters, [
        { key: 'search', chip: (value) => `“${value}”` },
        {
            key: 'state',
            chip: (value) => STATE_LABELS[value as PosPaymentState] ?? value,
        },
    ]);

    const columns: DataTableColumn<PosPaymentRow>[] = [
        {
            key: 'method',
            header: 'Payment method',
            cell: (row) => (
                <span className="font-medium">{row.paymentMethod}</span>
            ),
        },
        {
            key: 'state',
            header: 'Status',
            cell: (row) => (
                <div className="grid justify-items-start gap-1">
                    <Badge
                        variant={
                            row.state === 'mapped' ? 'secondary' : 'destructive'
                        }
                    >
                        {STATE_LABELS[row.state]}
                    </Badge>
                    {row.missingOutlets.length > 0 && (
                        <span className="text-muted-foreground text-xs">
                            At {row.missingOutlets.join(', ')}
                        </span>
                    )}
                </div>
            ),
        },
        {
            key: 'esbName',
            header: 'ESB name',
            cell: (row) => row.esbName ?? 'Not set',
        },
        {
            key: 'accounts',
            header: 'ERP account',
            cell: (row) =>
                row.accounts.length === 0 ? (
                    '—'
                ) : (
                    <ul className="grid gap-1">
                        {row.accounts.map((account) => (
                            <li key={account.outletCode ?? ''}>
                                {account.outletCode ?? 'All outlets'}:{' '}
                                {account.coaName
                                    ? `${account.coaNo} · ${account.coaName}`
                                    : account.coaNo}{' '}
                                ({account.merchantDiscountRate}%)
                            </li>
                        ))}
                    </ul>
                ),
        },
        {
            key: 'recaps',
            header: 'Recaps',
            align: 'right',
            cell: (row) => row.recaps,
        },
    ];

    if (canAdd) {
        columns.push({
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            label: 'Actions',
            align: 'right',
            cell: (row) =>
                row.state === 'new' ? (
                    <Button size="sm" variant="outline" asChild>
                        <Link
                            // The name may hold a slash: one path segment.
                            href={
                                create(encodeURIComponent(row.paymentMethod))
                                    .url
                            }
                            aria-label={`Add account for ${row.paymentMethod}`}
                        >
                            Add account
                        </Link>
                    </Button>
                ) : row.state === 'unnamed' ? (
                    <Button size="sm" variant="outline" asChild>
                        <Link
                            href={names().url}
                            aria-label={`Set the ESB name of ${row.paymentMethod}`}
                        >
                            Set ESB name
                        </Link>
                    </Button>
                ) : (
                    <Button size="sm" variant="ghost" asChild>
                        <Link
                            href={accountMappings().url}
                            aria-label={`Edit ${row.paymentMethod}`}
                        >
                            Edit
                        </Link>
                    </Button>
                ),
        });
    }

    return (
        <>
            <Head title="POS masters · Payment methods" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="POS masters"
                    description="Payment methods the POS sent in closing recaps. Give each an ERP account and its ESB name, so Push Sales can send its payments to the ESB."
                    actions={
                        canAdd ? (
                            <Button variant="outline" asChild>
                                <Link href={names().url}>Edit ESB names</Link>
                            </Button>
                        ) : undefined
                    }
                />

                <PosMasterNav current="payments" />

                <p className="text-muted-foreground text-sm">
                    The ESB refuses a payment method name it does not have, and
                    offers no way to create one from here. Send a new POS method
                    under a name the ESB already has, or create it in the ERP
                    first. Until it is set, sales using it wait in the gateway.
                </p>

                <FilterBar
                    id="pos-payments"
                    search={{
                        label: 'Payment method',
                        value: form.values.search!,
                        onChange: (value) => form.set('search', value),
                        placeholder: 'Payment method',
                    }}
                    {...form.bar}
                    defaultAdvancedOpen
                >
                    <SelectFilterField
                        id="pos-payments-state"
                        label="Status"
                        anyLabel="Any status"
                        options={(['new', 'unnamed', 'mapped'] as const).map(
                            (state) => ({
                                value: state,
                                label: `${STATE_LABELS[state]} (${counts[state]})`,
                            }),
                        )}
                        value={form.values.state ?? ''}
                        onChange={(state) => {
                            form.set('state', state);
                            form.apply({ ...form.values, state });
                        }}
                    />
                </FilterBar>

                <DataTable
                    caption="POS payment methods"
                    columns={columns}
                    rows={payments}
                    rowKey={(row) => row.paymentMethod}
                    empty="No payment method to show. They appear once a closing recap has carried payments."
                />
            </div>
        </>
    );
}
