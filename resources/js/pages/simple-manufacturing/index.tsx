import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { BulkDeleteDialog } from '@/components/bulk-delete-dialog';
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
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useListQuery } from '@/hooks/use-list-query';
import { usePermissions } from '@/hooks/use-permissions';
import { formatDate, formatQuantity } from '@/lib/format';
import {
    bulkDestroy as bulkDestroyRoute,
    create as createRoute,
    exportMethod as exportRoute,
    index as indexRoute,
    show as showRoute,
} from '@/routes/simple-manufacturing';
import type { Pagination } from '@/types/pagination';
import type { SimpleManufacturingSummary } from '@/types/production';
import { SIMPLE_MANUFACTURING_DELETABLE_STATUSES } from '@/types/production';

type Filters = {
    page?: number;
    limit?: number;
    number?: string;
    dateFrom?: string;
    dateTo?: string;
    branchId?: number;
    typeId?: number;
    bomName?: string;
    statusId?: number;
    [key: string]: string | number | undefined;
};

type Option = { id: number; name: string };

type Props = {
    entries: SimpleManufacturingSummary[];
    pagination: Pagination | null;
    filters: Filters;
    statuses: Option[];
    types: Option[];
};

const selectClass =
    'border-input bg-background focus-visible:border-ring focus-visible:ring-ring/50 h-9 rounded-md border px-3 text-sm shadow-xs outline-none focus-visible:ring-[3px]';

const baseColumns: DataTableColumn<SimpleManufacturingSummary>[] = [
    {
        key: 'number',
        header: 'Number',
        className: 'font-mono text-xs',
        cell: (entry) => (
            <Link
                href={showRoute(entry.number).url}
                className="underline-offset-4 hover:underline"
            >
                {entry.number}
            </Link>
        ),
    },
    {
        key: 'date',
        header: 'Date',
        cell: (entry) => formatDate(entry.date),
    },
    {
        key: 'type',
        header: 'Type',
        cell: (entry) => entry.typeName ?? '—',
    },
    {
        key: 'bom',
        header: 'Bill of material',
        cell: (entry) => entry.bomName ?? entry.bomCode ?? '—',
    },
    {
        key: 'branch',
        header: 'Branch',
        className: 'text-muted-foreground',
        cell: (entry) => entry.branchName ?? '—',
    },
    {
        key: 'qty',
        header: 'Qty',
        className: 'text-right tabular-nums',
        cell: (entry) => formatQuantity(entry.qty),
    },
    {
        key: 'status',
        header: 'Status',
        cell: (entry) => <StatusBadge status={entry.statusName} />,
    },
];

function deletable(entry: SimpleManufacturingSummary): boolean {
    return (
        entry.statusId !== null &&
        SIMPLE_MANUFACTURING_DELETABLE_STATUSES.includes(entry.statusId)
    );
}

/**
 * Simple manufacturing ([ESB-054]): one-step assemblies and disassemblies
 * against a bill of material, searched by number, branch, type, BOM, status
 * and date, and exported as CSV with the same filters (ADR-031).
 * Whoever manages it can delete one entry from its row, or pick several on
 * the page and delete them together ([ESB-055]).
 */
export default function SimpleManufacturingIndex({
    entries,
    pagination,
    filters,
    statuses,
    types,
}: Props) {
    const { can } = usePermissions();
    const manage = can('esb.invoke') && can('simple-manufacturing.manage');
    const list = useListQuery(indexRoute().url, filters);
    const [search, setSearch] = useState(filters.number ?? '');
    const [status, setStatus] = useState(
        filters.statusId === undefined ? '' : String(filters.statusId),
    );
    const [type, setType] = useState(
        filters.typeId === undefined ? '' : String(filters.typeId),
    );
    const [bomName, setBomName] = useState(filters.bomName ?? '');
    // The list carries no branch name of its own: a row of that branch
    // names it, otherwise its id does.
    const [branch, setBranch] = useState<{ id: number; name: string } | null>(
        filters.branchId === undefined
            ? null
            : {
                  id: filters.branchId,
                  name:
                      entries.find(
                          (entry) => entry.branchId === filters.branchId,
                      )?.branchName ?? `Branch #${filters.branchId}`,
              },
    );
    const [dates, setDates] = useState({
        from: filters.dateFrom ?? '',
        to: filters.dateTo ?? '',
    });

    const [selected, setSelected] = useState<string[]>([]);
    const [confirming, setConfirming] = useState<string[] | null>(null);
    const deletableRows = manage ? entries.filter(deletable) : [];
    // Only rows still on this page count: a new page or filter drops the rest.
    const picked = selected.filter((number) =>
        deletableRows.some((row) => row.number === number),
    );
    const allPicked =
        deletableRows.length > 0 && picked.length === deletableRows.length;

    function toggle(number: string, on: boolean) {
        setSelected(
            on
                ? [...picked, number]
                : picked.filter((pickedNumber) => pickedNumber !== number),
        );
    }

    const columns: DataTableColumn<SimpleManufacturingSummary>[] = manage
        ? [
              {
                  key: 'select',
                  header: (
                      <Checkbox
                          aria-label="Select all deletable simple manufacturing entries on this page"
                          disabled={deletableRows.length === 0}
                          checked={
                              allPicked
                                  ? true
                                  : picked.length > 0
                                    ? 'indeterminate'
                                    : false
                          }
                          onCheckedChange={() => {
                              setSelected(
                                  allPicked
                                      ? []
                                      : deletableRows.map((row) => row.number),
                              );
                          }}
                      />
                  ),
                  label: 'Select',
                  className: 'w-8',
                  cell: (row) =>
                      deletable(row) ? (
                          <Checkbox
                              aria-label={`Select ${row.number}`}
                              checked={picked.includes(row.number)}
                              onCheckedChange={(checked) => {
                                  toggle(row.number, checked === true);
                              }}
                          />
                      ) : null,
              },
              ...baseColumns,
              {
                  key: 'actions',
                  header: <span className="sr-only">Actions</span>,
                  label: 'Actions',
                  align: 'right',
                  cell: (row) =>
                      deletable(row) ? (
                          <Button
                              size="sm"
                              variant="ghost"
                              aria-label={`Delete ${row.number}`}
                              onClick={() => {
                                  setConfirming([row.number]);
                              }}
                          >
                              Delete
                          </Button>
                      ) : null,
              },
          ]
        : baseColumns;

    const nameOf = (options: Option[], id: number) =>
        options.find((option) => option.id === id)?.name ?? `#${id}`;

    const active: ActiveFilter[] = [
        ...(filters.number
            ? [{ key: 'number', label: `“${filters.number}”` }]
            : []),
        ...(filters.branchId === undefined
            ? []
            : [{ key: 'branchId', label: branch?.name ?? 'Branch' }]),
        ...(filters.typeId === undefined
            ? []
            : [{ key: 'typeId', label: nameOf(types, filters.typeId) }]),
        ...(filters.bomName
            ? [{ key: 'bomName', label: `BOM “${filters.bomName}”` }]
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
        } else if (key === 'branchId') {
            setBranch(null);
        } else if (key === 'typeId') {
            setType('');
        } else if (key === 'bomName') {
            setBomName('');
        } else {
            setDates((range) => ({
                ...range,
                [key === 'dateFrom' ? 'from' : 'to']: '',
            }));
        }
    }

    return (
        <>
            <Head title="Simple manufacturing" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="Simple manufacturing"
                    description="Assemblies and disassemblies against a bill of material, read live from the ERP."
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
                                    {
                                        kind: 'simple-manufacturing',
                                        label: 'Import',
                                    },
                                ]}
                            />
                            {manage && (
                                <Button asChild>
                                    <Link href={createRoute().url}>
                                        New simple manufacturing
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                <FilterBar
                    id="simple-manufacturing"
                    search={{
                        value: search,
                        onChange: setSearch,
                        placeholder: 'Number',
                    }}
                    onSubmit={() =>
                        list.apply({
                            number: search,
                            branchId: branch?.id,
                            typeId: type === '' ? undefined : Number(type),
                            bomName,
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
                        setType('');
                        setBomName('');
                        setBranch(null);
                        setDates({ from: '', to: '' });
                        list.reset();
                    }}
                    defaultAdvancedOpen={
                        filters.statusId !== undefined ||
                        filters.branchId !== undefined ||
                        filters.typeId !== undefined ||
                        Boolean(
                            filters.bomName ||
                            filters.dateFrom ||
                            filters.dateTo,
                        )
                    }
                >
                    <LookupCombobox
                        id="simple-manufacturing-branch"
                        label="Branch"
                        kind="branches"
                        value={branch === null ? null : String(branch.id)}
                        selectedLabel={branch?.name}
                        onChange={(option) =>
                            setBranch(
                                option === null
                                    ? null
                                    : {
                                          id: Number(option.value),
                                          name: option.label,
                                      },
                            )
                        }
                        placeholder="All branches"
                    />
                    <div className="grid gap-1.5">
                        <Label htmlFor="simple-manufacturing-type">Type</Label>
                        <select
                            id="simple-manufacturing-type"
                            className={selectClass}
                            value={type}
                            onChange={(event) => setType(event.target.value)}
                        >
                            <option value="">All</option>
                            {types.map((option) => (
                                <option key={option.id} value={option.id}>
                                    {option.name}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="simple-manufacturing-bom">
                            Bill of material
                        </Label>
                        <Input
                            id="simple-manufacturing-bom"
                            value={bomName}
                            maxLength={100}
                            onChange={(event) => setBomName(event.target.value)}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="simple-manufacturing-status">
                            Status
                        </Label>
                        <select
                            id="simple-manufacturing-status"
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
                        id="simple-manufacturing-date"
                        label="Date"
                        from={dates.from}
                        to={dates.to}
                        onChange={setDates}
                    />
                </FilterBar>

                {picked.length > 0 && (
                    <div className="bg-muted/50 flex items-center justify-between gap-4 rounded-md border px-4 py-2 text-sm">
                        <span>
                            {picked.length} simple manufacturing{' '}
                            {picked.length === 1 ? 'entry' : 'entries'} selected
                        </span>
                        <div className="flex gap-2">
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                    setSelected([]);
                                }}
                            >
                                Clear
                            </Button>
                            <Button
                                size="sm"
                                variant="destructive"
                                onClick={() => {
                                    setConfirming(picked);
                                }}
                            >
                                Delete selected ({picked.length})
                            </Button>
                        </div>
                    </div>
                )}

                <DataTable
                    caption="Simple manufacturing"
                    columns={columns}
                    rows={entries}
                    rowKey={(entry) => entry.number}
                    rowHref={(entry) => showRoute(entry.number).url}
                    empty="No simple manufacturing matched this filter. Try a wider date range or reset the filters."
                />

                <ListPagination
                    pagination={pagination}
                    noun="simple manufacturing entries"
                    onPageChange={list.goToPage}
                />
            </div>

            <BulkDeleteDialog
                url={bulkDestroyRoute().url}
                singular="simple manufacturing entry"
                plural="simple manufacturing entries"
                numbers={confirming}
                onClose={() => {
                    setConfirming(null);
                }}
                onDeleted={() => {
                    setSelected([]);
                }}
            />
        </>
    );
}
