import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { DateRangeField } from '@/components/date-range-field';
import { ExportCsvButton, exportQuery } from '@/components/export-csv-button';
import { FilterBar } from '@/components/filter-bar';
import type { ActiveFilter } from '@/components/filter-bar';
import { ImportLinks } from '@/components/import-links';
import { ListPagination } from '@/components/list-pagination';
import { LookupCombobox } from '@/components/lookup-combobox';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useListQuery } from '@/hooks/use-list-query';
import { usePermissions } from '@/hooks/use-permissions';
import { formatAmount, formatDate } from '@/lib/format';
import type { LookupOption } from '@/lib/lookups';
import {
    create as createRoute,
    exportMethod as exportRoute,
    index as indexRoute,
    show as showRoute,
} from '@/routes/simple-sales';
import type { Pagination } from '@/types/pagination';
import type { SimpleSaleSummary } from '@/types/sales';

type Filters = {
    page?: number;
    limit?: number;
    number?: string;
    dateFrom?: string;
    dateTo?: string;
    branchId?: number;
    customerId?: number;
    paymentId?: number;
    vatInvoiceNumber?: string;
    statusId?: number;
    [key: string]: string | number | undefined;
};

type Option = { id: number; name: string };

type Named = { id: number; name: string } | null;

type Props = {
    sales: SimpleSaleSummary[];
    pagination: Pagination | null;
    filters: Filters;
    statuses: Option[];
    payments: Option[];
};

const selectClass =
    'border-input bg-background focus-visible:border-ring focus-visible:ring-ring/50 h-9 rounded-md border px-3 text-sm shadow-xs outline-none focus-visible:ring-[3px]';

const columns: DataTableColumn<SimpleSaleSummary>[] = [
    {
        key: 'number',
        header: 'Number',
        className: 'font-mono text-xs',
        cell: (sale) => (
            <Link
                href={showRoute(sale.number).url}
                className="underline-offset-4 hover:underline"
            >
                {sale.number}
            </Link>
        ),
    },
    {
        key: 'date',
        header: 'Date',
        cell: (sale) => formatDate(sale.date),
    },
    {
        key: 'customer',
        header: 'Customer',
        cell: (sale) => sale.customerName ?? '—',
    },
    {
        key: 'branch',
        header: 'Branch',
        className: 'text-muted-foreground',
        cell: (sale) => sale.branchName ?? '—',
    },
    {
        key: 'payment',
        header: 'Payment',
        cell: (sale) => sale.paymentName ?? '—',
    },
    {
        key: 'total',
        header: 'Total',
        className: 'text-right tabular-nums',
        cell: (sale) => formatAmount(sale.total, sale.currencySign),
    },
    {
        key: 'status',
        header: 'Status',
        cell: (sale) => <StatusBadge status={sale.statusName} />,
    },
];

function fromOption(option: LookupOption | null): Named {
    return option === null
        ? null
        : { id: Number(option.value), name: option.label };
}

/**
 * Simple sales ([ESB-058]): goods or services sold to a customer and paid
 * in cash or on credit in one document, searched by number, branch,
 * customer, payment, VAT invoice, status and date, and exported as CSV with
 * the same filters (ADR-031).
 */
export default function SimpleSaleIndex({
    sales,
    pagination,
    filters,
    statuses,
    payments,
}: Props) {
    const { can } = usePermissions();
    const manage = can('esb.invoke') && can('simple-sales.manage');
    const list = useListQuery(indexRoute().url, filters);
    const [search, setSearch] = useState(filters.number ?? '');
    const [status, setStatus] = useState(
        filters.statusId === undefined ? '' : String(filters.statusId),
    );
    const [payment, setPayment] = useState(
        filters.paymentId === undefined ? '' : String(filters.paymentId),
    );
    const [vatInvoice, setVatInvoice] = useState(
        filters.vatInvoiceNumber ?? '',
    );
    // The list echoes ids only: a row of that branch / customer names it,
    // otherwise its id does.
    const [branch, setBranch] = useState<Named>(
        filters.branchId === undefined
            ? null
            : {
                  id: filters.branchId,
                  name:
                      sales.find((sale) => sale.branchId === filters.branchId)
                          ?.branchName ?? `Branch #${filters.branchId}`,
              },
    );
    const [customer, setCustomer] = useState<Named>(
        filters.customerId === undefined
            ? null
            : {
                  id: filters.customerId,
                  name:
                      sales.find(
                          (sale) => sale.customerId === filters.customerId,
                      )?.customerName ?? `Customer #${filters.customerId}`,
              },
    );
    const [dates, setDates] = useState({
        from: filters.dateFrom ?? '',
        to: filters.dateTo ?? '',
    });

    const nameOf = (options: Option[], id: number) =>
        options.find((option) => option.id === id)?.name ?? `#${id}`;

    const active: ActiveFilter[] = [
        ...(filters.number
            ? [{ key: 'number', label: `“${filters.number}”` }]
            : []),
        ...(filters.branchId === undefined
            ? []
            : [{ key: 'branchId', label: branch?.name ?? 'Branch' }]),
        ...(filters.customerId === undefined
            ? []
            : [{ key: 'customerId', label: customer?.name ?? 'Customer' }]),
        ...(filters.paymentId === undefined
            ? []
            : [
                  {
                      key: 'paymentId',
                      label: nameOf(payments, filters.paymentId),
                  },
              ]),
        ...(filters.vatInvoiceNumber
            ? [
                  {
                      key: 'vatInvoiceNumber',
                      label: `VAT invoice “${filters.vatInvoiceNumber}”`,
                  },
              ]
            : []),
        ...(filters.statusId === undefined
            ? []
            : [{ key: 'statusId', label: nameOf(statuses, filters.statusId) }]),
        ...(filters.dateFrom
            ? [
                  {
                      key: 'dateFrom',
                      label: `From ${formatDate(filters.dateFrom)}`,
                  },
              ]
            : []),
        ...(filters.dateTo
            ? [{ key: 'dateTo', label: `To ${formatDate(filters.dateTo)}` }]
            : []),
    ];

    function clearField(key: string) {
        if (key === 'number') {
            setSearch('');
        } else if (key === 'statusId') {
            setStatus('');
        } else if (key === 'paymentId') {
            setPayment('');
        } else if (key === 'vatInvoiceNumber') {
            setVatInvoice('');
        } else if (key === 'branchId') {
            setBranch(null);
        } else if (key === 'customerId') {
            setCustomer(null);
        } else {
            setDates((range) => ({
                ...range,
                [key === 'dateFrom' ? 'from' : 'to']: '',
            }));
        }
    }

    return (
        <>
            <Head title="Simple sales" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="Simple sales"
                    description="Sales of goods or services to a customer, read live from the ERP."
                    actions={
                        <>
                            <ExportCsvButton
                                href={
                                    exportRoute({ query: exportQuery(filters) })
                                        .url
                                }
                            />
                            <ImportLinks
                                canImport={manage}
                                imports={[
                                    { kind: 'simple-sales', label: 'Import' },
                                ]}
                            />
                            {manage && (
                                <Button asChild>
                                    <Link href={createRoute().url}>
                                        New simple sale
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                <FilterBar
                    id="simple-sales"
                    search={{
                        value: search,
                        onChange: setSearch,
                        placeholder: 'Number',
                    }}
                    onSubmit={() =>
                        list.apply({
                            number: search,
                            branchId: branch?.id,
                            customerId: customer?.id,
                            paymentId:
                                payment === '' ? undefined : Number(payment),
                            vatInvoiceNumber: vatInvoice,
                            statusId:
                                status === '' ? undefined : Number(status),
                            dateFrom: dates.from,
                            dateTo: dates.to,
                        })
                    }
                    active={active}
                    onRemove={(key) => {
                        clearField(key);
                        list.apply({
                            ...filters,
                            page: undefined,
                            [key]: undefined,
                        });
                    }}
                    onReset={() => {
                        setSearch('');
                        setStatus('');
                        setPayment('');
                        setVatInvoice('');
                        setBranch(null);
                        setCustomer(null);
                        setDates({ from: '', to: '' });
                        list.reset();
                    }}
                    defaultAdvancedOpen={
                        filters.statusId !== undefined ||
                        filters.branchId !== undefined ||
                        filters.customerId !== undefined ||
                        filters.paymentId !== undefined ||
                        Boolean(
                            filters.vatInvoiceNumber ||
                            filters.dateFrom ||
                            filters.dateTo,
                        )
                    }
                >
                    <LookupCombobox
                        id="simple-sales-customer"
                        label="Customer"
                        kind="customers"
                        value={customer === null ? null : String(customer.id)}
                        selectedLabel={customer?.name}
                        onChange={(option) => setCustomer(fromOption(option))}
                        placeholder="All customers"
                    />
                    <LookupCombobox
                        id="simple-sales-branch"
                        label="Branch"
                        kind="branches"
                        value={branch === null ? null : String(branch.id)}
                        selectedLabel={branch?.name}
                        onChange={(option) => setBranch(fromOption(option))}
                        placeholder="All branches"
                    />
                    <div className="grid gap-1.5">
                        <Label htmlFor="simple-sales-payment">Payment</Label>
                        <select
                            id="simple-sales-payment"
                            className={selectClass}
                            value={payment}
                            onChange={(event) => setPayment(event.target.value)}
                        >
                            <option value="">All</option>
                            {payments.map((option) => (
                                <option key={option.id} value={option.id}>
                                    {option.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="simple-sales-vat-invoice">
                            VAT invoice
                        </Label>
                        <Input
                            id="simple-sales-vat-invoice"
                            value={vatInvoice}
                            maxLength={64}
                            onChange={(event) =>
                                setVatInvoice(event.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="simple-sales-status">Status</Label>
                        <select
                            id="simple-sales-status"
                            className={selectClass}
                            value={status}
                            onChange={(event) => setStatus(event.target.value)}
                        >
                            <option value="">All</option>
                            {statuses.map((option) => (
                                <option key={option.id} value={option.id}>
                                    {option.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <DateRangeField
                        id="simple-sales-date"
                        label="Date"
                        from={dates.from}
                        to={dates.to}
                        onChange={setDates}
                    />
                </FilterBar>

                <DataTable
                    caption="Simple sales"
                    columns={columns}
                    rows={sales}
                    rowKey={(sale) => sale.number}
                    rowHref={(sale) => showRoute(sale.number).url}
                    empty="No simple sales matched this filter. Try a wider date range or reset the filters."
                />

                <ListPagination
                    pagination={pagination}
                    noun="simple sales"
                    onPageChange={list.goToPage}
                />
            </div>
        </>
    );
}
