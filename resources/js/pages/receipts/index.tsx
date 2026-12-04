import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { DateRangeField } from '@/components/date-range-field';
import { ExportCsvButton, exportQuery } from '@/components/export-csv-button';
import { FilterBar } from '@/components/filter-bar';
import { ImportLinks } from '@/components/import-links';
import type { ActiveFilter } from '@/components/filter-bar';
import { ListPagination } from '@/components/list-pagination';
import { LookupCombobox } from '@/components/lookup-combobox';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { useListQuery } from '@/hooks/use-list-query';
import { usePermissions } from '@/hooks/use-permissions';
import { formatAmount, formatDate } from '@/lib/format';
import type { LookupOption } from '@/lib/lookups';
import {
    create as cashCreateRoute,
    exportMethod as cashExportRoute,
    index as cashIndexRoute,
} from '@/routes/cash-received';
import {
    create as createRoute,
    exportMethod as exportRoute,
    index as indexRoute,
    show as showRoute,
} from '@/routes/receipts';
import type { ReceiptSummary } from '@/types/finance';
import type { Pagination } from '@/types/pagination';

type Filters = {
    page?: number;
    limit?: number;
    number?: string;
    dateFrom?: string;
    dateTo?: string;
    branchId?: number;
    customerId?: number;
    paymentId?: number;
    statusId?: number;
    [key: string]: string | number | undefined;
};

type Option = { id: number; name: string };

type Named = { id: number; name: string } | null;

type Props = {
    receipts: ReceiptSummary[];
    pagination: Pagination | null;
    filters: Filters;
    statuses: Option[];
    payments: Option[];
    /** Cash Received: the same list locked to cash by the server. */
    cashOnly: boolean;
};

const selectClass =
    'border-input bg-background focus-visible:border-ring focus-visible:ring-ring/50 h-9 rounded-md border px-3 text-sm shadow-xs outline-none focus-visible:ring-[3px]';

function columns(cashOnly: boolean): DataTableColumn<ReceiptSummary>[] {
    return [
        {
            key: 'number',
            header: 'Number',
            className: 'font-mono text-xs',
            cell: (receipt) => (
                <Link
                    href={showRoute(receipt.number).url}
                    className="underline-offset-4 hover:underline"
                >
                    {receipt.number}
                </Link>
            ),
        },
        {
            key: 'date',
            header: 'Date',
            cell: (receipt) => formatDate(receipt.date),
        },
        {
            key: 'customer',
            header: 'Customer',
            cell: (receipt) => receipt.customerName ?? '—',
        },
        {
            key: 'branch',
            header: 'Branch',
            className: 'text-muted-foreground',
            cell: (receipt) => receipt.branchName ?? '—',
        },
        ...(cashOnly
            ? []
            : [
                  {
                      key: 'payment',
                      header: 'Payment',
                      cell: (receipt: ReceiptSummary) =>
                          receipt.paymentName ?? '—',
                  },
              ]),
        {
            key: 'total',
            header: 'Total',
            className: 'text-right tabular-nums',
            cell: (receipt) => formatAmount(receipt.total),
        },
        {
            key: 'status',
            header: 'Status',
            cell: (receipt) => <StatusBadge status={receipt.statusName} />,
        },
    ];
}

function fromOption(option: LookupOption | null): Named {
    return option === null
        ? null
        : { id: Number(option.value), name: option.label };
}

/**
 * Receipts ([ESB-062]): money received into a cash / bank account or
 * billed to a customer, searched by number, branch, customer, payment,
 * status and date, and exported as CSV with the same filters (ADR-031).
 *
 * Cash Received is this list locked to cash by the server: no payment
 * filter or column, and its own export.
 */
export default function ReceiptIndex({
    receipts,
    pagination,
    filters,
    statuses,
    payments,
    cashOnly,
}: Props) {
    const { can } = usePermissions();
    const manage = can('esb.invoke') && can('receipts.manage');
    const title = cashOnly ? 'Cash received' : 'Receipts';
    const list = useListQuery(
        cashOnly ? cashIndexRoute().url : indexRoute().url,
        filters,
    );
    const [search, setSearch] = useState(filters.number ?? '');
    const [status, setStatus] = useState(
        filters.statusId === undefined ? '' : String(filters.statusId),
    );
    const [payment, setPayment] = useState(
        filters.paymentId === undefined ? '' : String(filters.paymentId),
    );
    // The rows carry names only: filtered by a branch / customer, every row
    // shares it, so the first row names it; otherwise its id does.
    const [branch, setBranch] = useState<Named>(
        filters.branchId === undefined
            ? null
            : {
                  id: filters.branchId,
                  name:
                      receipts[0]?.branchName ?? `Branch #${filters.branchId}`,
              },
    );
    const [customer, setCustomer] = useState<Named>(
        filters.customerId === undefined
            ? null
            : {
                  id: filters.customerId,
                  name:
                      receipts[0]?.customerName ??
                      `Customer #${filters.customerId}`,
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
        ...(cashOnly || filters.paymentId === undefined
            ? []
            : [
                  {
                      key: 'paymentId',
                      label: nameOf(payments, filters.paymentId),
                  },
              ]),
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

    const exportHref = cashOnly
        ? cashExportRoute({ query: exportQuery(filters) }).url
        : exportRoute({ query: exportQuery(filters) }).url;

    return (
        <>
            <Head title={title} />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title={title}
                    description={
                        cashOnly
                            ? 'Cash receipts into a cash or bank account, read live from the ERP.'
                            : 'Money received in cash or billed to a customer, read live from the ERP.'
                    }
                    actions={
                        <>
                            <ExportCsvButton href={exportHref} />
                            {!cashOnly && (
                                <ImportLinks
                                    canImport={manage}
                                    imports={[
                                        { kind: 'receipts', label: 'Import' },
                                    ]}
                                />
                            )}
                            {manage && (
                                <Button asChild>
                                    <Link
                                        href={
                                            cashOnly
                                                ? cashCreateRoute().url
                                                : createRoute().url
                                        }
                                    >
                                        {cashOnly
                                            ? 'New cash receipt'
                                            : 'New receipt'}
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                <FilterBar
                    id="receipts"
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
                                cashOnly || payment === ''
                                    ? undefined
                                    : Number(payment),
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
                        Boolean(filters.dateFrom || filters.dateTo)
                    }
                >
                    <LookupCombobox
                        id="receipts-customer"
                        label="Customer"
                        kind="customers"
                        value={customer === null ? null : String(customer.id)}
                        selectedLabel={customer?.name}
                        onChange={(option) => setCustomer(fromOption(option))}
                        placeholder="All customers"
                    />
                    <LookupCombobox
                        id="receipts-branch"
                        label="Branch"
                        kind="branches"
                        value={branch === null ? null : String(branch.id)}
                        selectedLabel={branch?.name}
                        onChange={(option) => setBranch(fromOption(option))}
                        placeholder="All branches"
                    />
                    {!cashOnly && (
                        <div className="grid gap-1.5">
                            <Label htmlFor="receipts-payment">Payment</Label>
                            <select
                                id="receipts-payment"
                                className={selectClass}
                                value={payment}
                                onChange={(event) =>
                                    setPayment(event.target.value)
                                }
                            >
                                <option value="">All</option>
                                {payments.map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}
                    <div className="grid gap-1.5">
                        <Label htmlFor="receipts-status">Status</Label>
                        <select
                            id="receipts-status"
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
                        id="receipts-date"
                        label="Date"
                        from={dates.from}
                        to={dates.to}
                        onChange={setDates}
                    />
                </FilterBar>

                <DataTable
                    caption={title}
                    columns={columns(cashOnly)}
                    rows={receipts}
                    rowKey={(receipt) => receipt.number}
                    rowHref={(receipt) => showRoute(receipt.number).url}
                    empty={
                        cashOnly
                            ? 'No cash receipts matched this filter. Try a wider date range or reset the filters.'
                            : 'No receipts matched this filter. Try a wider date range or reset the filters.'
                    }
                />

                <ListPagination
                    pagination={pagination}
                    noun={cashOnly ? 'cash receipts' : 'receipts'}
                    onPageChange={list.goToPage}
                />
            </div>
        </>
    );
}
