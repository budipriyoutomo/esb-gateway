import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { DateRangeField } from '@/components/date-range-field';
import { ExportCsvButton, exportQuery } from '@/components/export-csv-button';
import { FilterBar } from '@/components/filter-bar';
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
    create as createRoute,
    exportMethod as exportRoute,
    index as indexRoute,
    show as showRoute,
} from '@/routes/intercash';
import type { IntercashSummary } from '@/types/finance';
import type { Pagination } from '@/types/pagination';

type Filters = {
    page?: number;
    limit?: number;
    number?: string;
    dateFrom?: string;
    dateTo?: string;
    sourceBranchId?: number;
    destinationBranchId?: number;
    statusId?: number;
    [key: string]: string | number | undefined;
};

type Option = { id: number; name: string };

type Named = { id: number; name: string } | null;

type Props = {
    transfers: IntercashSummary[];
    pagination: Pagination | null;
    filters: Filters;
    statuses: Option[];
};

const selectClass =
    'border-input bg-background focus-visible:border-ring focus-visible:ring-ring/50 h-9 rounded-md border px-3 text-sm shadow-xs outline-none focus-visible:ring-[3px]';

function Side({
    branch,
    account,
}: {
    branch: string | null;
    account: string | null;
}) {
    return (
        <>
            <div>{branch ?? '—'}</div>
            {account && (
                <div className="text-muted-foreground font-mono text-xs">
                    {account}
                </div>
            )}
        </>
    );
}

const columns: DataTableColumn<IntercashSummary>[] = [
    {
        key: 'number',
        header: 'Number',
        className: 'font-mono text-xs',
        cell: (transfer) => (
            <Link
                href={showRoute(transfer.number).url}
                className="underline-offset-4 hover:underline"
            >
                {transfer.number}
            </Link>
        ),
    },
    {
        key: 'date',
        header: 'Date',
        cell: (transfer) => formatDate(transfer.date),
    },
    {
        key: 'from',
        header: 'From',
        cell: (transfer) => (
            <Side
                branch={transfer.sourceBranchName}
                account={transfer.sourceAccountNumber}
            />
        ),
    },
    {
        key: 'to',
        header: 'To',
        cell: (transfer) => (
            <Side
                branch={transfer.destinationBranchName}
                account={transfer.destinationAccountNumber}
            />
        ),
    },
    {
        key: 'amount',
        header: 'Amount',
        className: 'text-right tabular-nums',
        cell: (transfer) => formatAmount(transfer.sourceTotal),
    },
    {
        key: 'status',
        header: 'Status',
        cell: (transfer) => <StatusBadge status={transfer.statusName} />,
    },
];

function fromOption(option: LookupOption | null): Named {
    return option === null
        ? null
        : { id: Number(option.value), name: option.label };
}

/**
 * Intercash ([ESB-066]): money moved between the company's own cash / bank
 * accounts, searched by number, source and destination branch, status and
 * date, and exported as CSV with the same filters (ADR-031).
 */
export default function IntercashIndex({
    transfers,
    pagination,
    filters,
    statuses,
}: Props) {
    const { can } = usePermissions();
    const manage = can('esb.invoke') && can('intercash.manage');
    const list = useListQuery(indexRoute().url, filters);
    const [search, setSearch] = useState(filters.number ?? '');
    const [status, setStatus] = useState(
        filters.statusId === undefined ? '' : String(filters.statusId),
    );
    // Filtered by a branch, every row shares it, so the first row names it;
    // otherwise its id does.
    const [source, setSource] = useState<Named>(
        filters.sourceBranchId === undefined
            ? null
            : {
                  id: filters.sourceBranchId,
                  name:
                      transfers[0]?.sourceBranchName ??
                      `Branch #${filters.sourceBranchId}`,
              },
    );
    const [destination, setDestination] = useState<Named>(
        filters.destinationBranchId === undefined
            ? null
            : {
                  id: filters.destinationBranchId,
                  name:
                      transfers[0]?.destinationBranchName ??
                      `Branch #${filters.destinationBranchId}`,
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
        ...(filters.sourceBranchId === undefined
            ? []
            : [
                  {
                      key: 'sourceBranchId',
                      label: `From ${source?.name ?? 'branch'}`,
                  },
              ]),
        ...(filters.destinationBranchId === undefined
            ? []
            : [
                  {
                      key: 'destinationBranchId',
                      label: `To ${destination?.name ?? 'branch'}`,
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
        } else if (key === 'sourceBranchId') {
            setSource(null);
        } else if (key === 'destinationBranchId') {
            setDestination(null);
        } else {
            setDates((range) => ({
                ...range,
                [key === 'dateFrom' ? 'from' : 'to']: '',
            }));
        }
    }

    return (
        <>
            <Head title="Intercash" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="Intercash"
                    description="Transfers between the company's own cash and bank accounts, read live from the ERP."
                    actions={
                        <>
                            <ExportCsvButton
                                href={
                                    exportRoute({ query: exportQuery(filters) })
                                        .url
                                }
                            />
                            {manage && (
                                <Button asChild>
                                    <Link href={createRoute().url}>
                                        New transfer
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                <FilterBar
                    id="intercash"
                    search={{
                        value: search,
                        onChange: setSearch,
                        placeholder: 'Number',
                    }}
                    onSubmit={() =>
                        list.apply({
                            number: search,
                            sourceBranchId: source?.id,
                            destinationBranchId: destination?.id,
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
                        setSource(null);
                        setDestination(null);
                        setDates({ from: '', to: '' });
                        list.reset();
                    }}
                    defaultAdvancedOpen={
                        filters.statusId !== undefined ||
                        filters.sourceBranchId !== undefined ||
                        filters.destinationBranchId !== undefined ||
                        Boolean(filters.dateFrom || filters.dateTo)
                    }
                >
                    <LookupCombobox
                        id="intercash-source-branch"
                        label="From branch"
                        kind="branches"
                        value={source === null ? null : String(source.id)}
                        selectedLabel={source?.name}
                        onChange={(option) => setSource(fromOption(option))}
                        placeholder="All branches"
                    />
                    <LookupCombobox
                        id="intercash-destination-branch"
                        label="To branch"
                        kind="branches"
                        value={
                            destination === null ? null : String(destination.id)
                        }
                        selectedLabel={destination?.name}
                        onChange={(option) =>
                            setDestination(fromOption(option))
                        }
                        placeholder="All branches"
                    />
                    <div className="grid gap-1.5">
                        <Label htmlFor="intercash-status">Status</Label>
                        <select
                            id="intercash-status"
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
                        id="intercash-date"
                        label="Date"
                        from={dates.from}
                        to={dates.to}
                        onChange={setDates}
                    />
                </FilterBar>

                <DataTable
                    caption="Intercash"
                    columns={columns}
                    rows={transfers}
                    rowKey={(transfer) => transfer.number}
                    rowHref={(transfer) => showRoute(transfer.number).url}
                    empty="No transfers matched this filter. Try a wider date range or reset the filters."
                />

                <ListPagination
                    pagination={pagination}
                    noun="transfers"
                    onPageChange={list.goToPage}
                />
            </div>
        </>
    );
}
