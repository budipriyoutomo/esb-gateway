import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { DateRangeField } from '@/components/date-range-field';
import { ListPagination } from '@/components/list-pagination';
import { PageHeader } from '@/components/page-header';
import { SelectFilterField } from '@/components/select-filter-field';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatDate, formatDateTime } from '@/lib/format';
import { fromPaginator } from '@/lib/pagination';
import type { LaravelPaginator } from '@/lib/pagination';
import { syncStatusLabel, syncStatusVariant } from '@/lib/transaction-sync';
import type {
    SyncDocumentSummary,
    SyncRunSummary,
} from '@/lib/transaction-sync';
import {
    index as transactionSyncIndex,
    pull as transactionSyncPull,
    push as transactionSyncPush,
    show as transactionSyncShow,
    validate as transactionSyncValidate,
} from '@/routes/transaction-sync';

type DocumentTypeOption = {
    value: string;
    label: string;
    /** False when a type's branches are on its lines (memorial journal). */
    filtersByBranch: boolean;
};

/**
 * The active branches of one connection, read only when the pull form asks
 * for them (a partial reload with ?branches_from=).
 */
type SourceBranches = {
    connection: string;
    branches: { id: number; name: string; code: string | null }[];
    error: string | null;
};

type Props = {
    documents: LaravelPaginator<SyncDocumentSummary>;
    counts: Record<string, number>;
    filters: { status: string | null; type: string | null };
    runs: SyncRunSummary[];
    busy: boolean;
    documentTypes: DocumentTypeOption[];
    connectionNames: string[];
    statuses: string[];
    canRun: boolean;
    environment: string;
    sourceBranches?: SourceBranches | null;
};

const POLL_MS = 3000;

const columns: DataTableColumn<SyncDocumentSummary>[] = [
    {
        key: 'number',
        header: 'Source number',
        className: 'font-mono text-xs',
        cell: (document) => (
            <Link
                href={transactionSyncShow(document.id).url}
                className="underline-offset-2 hover:underline"
            >
                {document.sourceNumber}
            </Link>
        ),
    },
    {
        key: 'date',
        header: 'Date',
        className: 'text-xs',
        cell: (document) => formatDate(document.sourceDate),
    },
    {
        key: 'branch',
        header: 'Branch',
        className: 'text-xs',
        cell: (document) => document.sourceBranchName ?? '—',
    },
    {
        key: 'route',
        header: 'From → to',
        className: 'text-muted-foreground font-mono text-xs',
        cell: (document) =>
            `${document.sourceConnection} → ${document.targetConnection}`,
    },
    {
        key: 'sourceStatus',
        header: 'Status at source',
        className: 'text-muted-foreground text-xs',
        cell: (document) => document.sourceStatusName ?? '—',
    },
    {
        key: 'status',
        header: 'Sync status',
        cell: (document) => (
            <Badge variant={syncStatusVariant(document.status)}>
                {syncStatusLabel(document.status)}
            </Badge>
        ),
    },
    {
        key: 'targetNumber',
        header: 'Target number',
        className: 'font-mono text-xs',
        cell: (document) => document.targetNumber ?? '—',
    },
];

/**
 * The one control on this screen that writes to an ESB, behind a
 * confirmation that names the target connection and its environment.
 */
function SendDialog({
    pair,
    typeLabel,
    readyCount,
    environment,
    busy,
}: {
    pair: {
        document_type: string;
        source_connection: string;
        target_connection: string;
    };
    typeLabel: string;
    readyCount: number;
    environment: string;
    busy: boolean;
}) {
    const [open, setOpen] = useState(false);
    const target = pair.target_connection;

    return (
        <>
            <Button
                type="button"
                size="sm"
                disabled={busy || target === ''}
                onClick={() => {
                    setOpen(true);
                }}
            >
                Send ready documents
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Send to {target}?</DialogTitle>
                        <DialogDescription>
                            This will write up to {readyCount}{' '}
                            {typeLabel.toLowerCase()}s into {target} (
                            {environment}). Documents authorized in{' '}
                            {pair.source_connection} are authorized in {target}{' '}
                            as well. A create cannot be undone from here.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter className="gap-2">
                        <Button
                            variant="outline"
                            onClick={() => {
                                setOpen(false);
                            }}
                        >
                            Cancel
                        </Button>
                        <Button
                            onClick={() => {
                                setOpen(false);
                                router.post(transactionSyncPush().url, pair, {
                                    preserveScroll: true,
                                });
                            }}
                        >
                            Send to {target}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

function branchLabel(branch: SourceBranches['branches'][number]): string {
    return branch.code ? `${branch.name} (${branch.code})` : branch.name;
}

/**
 * Narrows a pull to some of the source's branches. Nothing chosen means
 * every branch. The list is the source connection's own (its branch ids are
 * what a pull filters on), and it is read from the ESB only on request.
 */
function BranchPicker({
    source,
    typeLabel,
    enabled,
    loaded,
    selected,
    onChange,
}: {
    source: string;
    typeLabel: string;
    enabled: boolean;
    loaded: SourceBranches | null;
    selected: number[];
    onChange: (ids: number[]) => void;
}) {
    const [loading, setLoading] = useState(false);
    const [query, setQuery] = useState('');

    if (!enabled) {
        return (
            <p className="text-muted-foreground text-xs">
                {typeLabel} pulls cannot be narrowed to branches: their branches
                are on the lines, so every branch is pulled.
            </p>
        );
    }

    // A list read for another connection says nothing about this source.
    const list = loaded?.connection === source ? loaded : null;
    const needle = query.trim().toLowerCase();
    const shown =
        list?.branches.filter(
            (branch) =>
                needle === '' ||
                branch.name.toLowerCase().includes(needle) ||
                (branch.code ?? '').toLowerCase().includes(needle),
        ) ?? [];

    function read() {
        setLoading(true);
        router.reload({
            only: ['sourceBranches'],
            data: { branches_from: source },
            onFinish: () => {
                setLoading(false);
            },
        });
    }

    function toggle(id: number, checked: boolean) {
        onChange(
            checked
                ? [...selected, id]
                : selected.filter((selectedId) => selectedId !== id),
        );
    }

    return (
        <fieldset className="grid gap-2">
            <legend className="text-sm font-medium">Branches</legend>
            <div className="flex flex-wrap items-center gap-2 text-xs">
                <span className="text-muted-foreground">
                    {selected.length === 0
                        ? 'All branches'
                        : `${String(selected.length)} branch${selected.length === 1 ? '' : 'es'} chosen`}
                </span>
                {list === null && (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={loading}
                        onClick={read}
                    >
                        {loading ? 'Reading branches…' : 'Choose branches'}
                    </Button>
                )}
                {list !== null && selected.length > 0 && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => {
                            onChange([]);
                        }}
                    >
                        Clear
                    </Button>
                )}
            </div>

            {list?.error && (
                <div className="flex flex-wrap items-center gap-2 text-xs">
                    <p className="text-destructive">{list.error}</p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={loading}
                        onClick={read}
                    >
                        Try again
                    </Button>
                </div>
            )}

            {list !== null && list.error === null && (
                <div className="grid gap-2">
                    <Input
                        type="search"
                        aria-label="Find a branch"
                        placeholder="Find a branch by name or code"
                        className="w-72"
                        value={query}
                        onChange={(event) => {
                            setQuery(event.target.value);
                        }}
                    />
                    <ul className="grid max-h-56 gap-1.5 overflow-y-auto rounded-md border p-2 sm:grid-cols-2 lg:grid-cols-3">
                        {shown.map((branch) => {
                            const id = `sync-branch-${String(branch.id)}`;

                            return (
                                <li
                                    key={branch.id}
                                    className="flex items-center gap-2"
                                >
                                    <Checkbox
                                        id={id}
                                        checked={selected.includes(branch.id)}
                                        onCheckedChange={(checked) => {
                                            toggle(branch.id, checked === true);
                                        }}
                                    />
                                    <Label
                                        htmlFor={id}
                                        className="text-xs font-normal"
                                    >
                                        {branchLabel(branch)}
                                    </Label>
                                </li>
                            );
                        })}
                        {shown.length === 0 && (
                            <li className="text-muted-foreground text-xs">
                                {list.branches.length === 0
                                    ? `${source} has no active branch.`
                                    : 'No branch matches.'}
                            </li>
                        )}
                    </ul>
                </div>
            )}
        </fieldset>
    );
}

function PullForm({
    documentTypes,
    connectionNames,
    busy,
    readyCount,
    environment,
    sourceBranches,
}: {
    documentTypes: Props['documentTypes'];
    connectionNames: string[];
    busy: boolean;
    readyCount: number;
    environment: string;
    sourceBranches: SourceBranches | null;
}) {
    const form = useForm({
        document_type: documentTypes[0]?.value ?? '',
        source_connection: 'default',
        target_connection:
            connectionNames.find((name) => name !== 'default') ?? '',
        date_from: '',
        date_to: '',
        branch_ids: [] as number[],
    });

    const chosenType = documentTypes.find(
        (type) => type.value === form.data.document_type,
    );

    const targets = connectionNames.filter(
        (name) => name !== form.data.source_connection,
    );

    function submit(event: React.FormEvent) {
        event.preventDefault();
        form.post(transactionSyncPull().url, { preserveScroll: true });
    }

    function validate(refreshMapping: boolean) {
        router.post(
            transactionSyncValidate().url,
            {
                document_type: form.data.document_type,
                source_connection: form.data.source_connection,
                target_connection: form.data.target_connection,
                refresh_mapping: refreshMapping,
            },
            { preserveScroll: true },
        );
    }

    return (
        <form
            onSubmit={submit}
            aria-label="Pull transactions"
            className="bg-card grid gap-4 rounded-xl border p-4"
        >
            <div>
                <h2 className="text-sm font-medium">Pull transactions</h2>
                <p className="text-muted-foreground text-xs">
                    Pull reads the source connection and stores a copy of each
                    document here, then checks every branch, template and
                    product against the target by code. Only “Send ready
                    documents” writes, and only to the target.
                </p>
            </div>

            <div className="flex flex-wrap items-end gap-4">
                <div className="grid gap-1.5">
                    <Label htmlFor="sync-type">Type</Label>
                    <Select
                        value={form.data.document_type}
                        onValueChange={(value) => {
                            const filtersByBranch =
                                documentTypes.find(
                                    (type) => type.value === value,
                                )?.filtersByBranch ?? false;

                            form.setData({
                                ...form.data,
                                document_type: value,
                                branch_ids: filtersByBranch
                                    ? form.data.branch_ids
                                    : [],
                            });
                        }}
                    >
                        <SelectTrigger id="sync-type" className="w-48">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {documentTypes.map((type) => (
                                <SelectItem key={type.value} value={type.value}>
                                    {type.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                <div className="grid gap-1.5">
                    <Label htmlFor="sync-source">From connection</Label>
                    <Select
                        value={form.data.source_connection}
                        onValueChange={(value) => {
                            // Branch ids belong to one connection.
                            form.setData({
                                ...form.data,
                                source_connection: value,
                                branch_ids: [],
                            });
                        }}
                    >
                        <SelectTrigger id="sync-source" className="w-40">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {connectionNames.map((name) => (
                                <SelectItem key={name} value={name}>
                                    {name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                <div className="grid gap-1.5">
                    <Label htmlFor="sync-target">To connection</Label>
                    <Select
                        value={form.data.target_connection}
                        onValueChange={(value) => {
                            form.setData('target_connection', value);
                        }}
                    >
                        <SelectTrigger id="sync-target" className="w-40">
                            <SelectValue placeholder="Pick one" />
                        </SelectTrigger>
                        <SelectContent>
                            {targets.map((name) => (
                                <SelectItem key={name} value={name}>
                                    {name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                <DateRangeField
                    id="sync-period"
                    label="Document date"
                    from={form.data.date_from}
                    to={form.data.date_to}
                    onChange={(range) => {
                        form.setData({
                            ...form.data,
                            date_from: range.from,
                            date_to: range.to,
                        });
                    }}
                />

                <Button type="submit" disabled={form.processing || busy}>
                    {busy ? 'A run is going…' : 'Pull'}
                </Button>
            </div>

            <BranchPicker
                source={form.data.source_connection}
                typeLabel={chosenType?.label ?? 'Document'}
                enabled={chosenType?.filtersByBranch ?? false}
                loaded={sourceBranches}
                selected={form.data.branch_ids}
                onChange={(ids) => {
                    form.setData('branch_ids', ids);
                }}
            />

            <div className="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={busy || form.data.target_connection === ''}
                    onClick={() => {
                        validate(false);
                    }}
                >
                    Validate again
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    disabled={busy || form.data.target_connection === ''}
                    onClick={() => {
                        validate(true);
                    }}
                >
                    Reload mapping and validate
                </Button>
                <SendDialog
                    pair={{
                        document_type: form.data.document_type,
                        source_connection: form.data.source_connection,
                        target_connection: form.data.target_connection,
                    }}
                    typeLabel={chosenType?.label ?? 'Document'}
                    readyCount={readyCount}
                    environment={environment}
                    busy={busy}
                />
                <span className="text-muted-foreground text-xs">
                    Matched branches and templates are remembered per connection
                    pair. Reload them after master data changes in the target.
                </span>
            </div>

            {targets.length === 0 && (
                <p className="text-muted-foreground text-xs">
                    There is no other connection to send to yet. Add one (for
                    example <code>db2</code>) on the ESB connections screen.
                </p>
            )}

            {Object.values(form.errors).length > 0 && (
                <ul className="text-destructive list-disc pl-5 text-xs">
                    {Object.entries(form.errors).map(([field, message]) => (
                        <li key={field}>{message}</li>
                    ))}
                </ul>
            )}
        </form>
    );
}

function RunsTable({ runs }: { runs: SyncRunSummary[] }) {
    if (runs.length === 0) {
        return null;
    }

    return (
        <section aria-label="Recent runs" className="grid gap-2">
            <h2 className="text-sm font-medium">Recent runs</h2>
            <ul className="grid gap-2">
                {runs.map((run) => (
                    <li key={run.id} className="rounded-xl border p-3 text-xs">
                        <div className="flex flex-wrap items-center gap-2">
                            <Badge
                                variant={
                                    run.status === 'stopped'
                                        ? 'destructive'
                                        : run.status === 'running'
                                          ? 'secondary'
                                          : 'default'
                                }
                            >
                                {run.status}
                            </Badge>
                            <span className="font-medium">{run.step}</span>
                            <span className="font-mono">
                                {run.sourceConnection} → {run.targetConnection}
                            </span>
                            {run.filters.date_from !== undefined && (
                                <span className="text-muted-foreground">
                                    {formatDate(run.filters.date_from)} –{' '}
                                    {formatDate(run.filters.date_to)}
                                </span>
                            )}
                            {(run.filters.branch_ids?.length ?? 0) > 0 && (
                                <span className="text-muted-foreground">
                                    {String(run.filters.branch_ids?.length)}{' '}
                                    branch
                                    {run.filters.branch_ids?.length === 1
                                        ? ''
                                        : 'es'}
                                </span>
                            )}
                            {run.filters.refresh_mapping === true && (
                                <span className="text-muted-foreground">
                                    mapping reloaded
                                </span>
                            )}
                            <span className="text-muted-foreground">
                                {run.user ?? 'System'},{' '}
                                {formatDateTime(run.startedAt)}
                            </span>
                        </div>
                        {Object.keys(run.counts).length > 0 && (
                            <p className="text-muted-foreground mt-1">
                                {Object.entries(run.counts)
                                    .map(
                                        ([key, value]) =>
                                            `${key.replace('_', ' ')}: ${String(value)}`,
                                    )
                                    .join(' · ')}
                            </p>
                        )}
                        {run.stoppedReason && (
                            <p className="text-destructive mt-1">
                                {run.stoppedReason}
                            </p>
                        )}
                    </li>
                ))}
            </ul>
        </section>
    );
}

export default function TransactionSyncIndex({
    documents,
    counts,
    filters,
    runs,
    busy,
    documentTypes,
    connectionNames,
    statuses,
    canRun,
    environment,
    sourceBranches = null,
}: Props) {
    // While a run holds the pair, refresh what it has done so far.
    useEffect(() => {
        if (!busy) {
            return;
        }

        const timer = window.setInterval(() => {
            router.reload({ only: ['documents', 'counts', 'runs', 'busy'] });
        }, POLL_MS);

        return () => {
            window.clearInterval(timer);
        };
    }, [busy]);

    // The list's filters as a query, leaving out the ones not applied.
    function query(status: string | null, type: string | null) {
        return {
            ...(type === null ? {} : { type }),
            ...(status === null ? {} : { status }),
        };
    }

    function filterBy(status: string | null, type: string | null) {
        router.get(transactionSyncIndex().url, query(status, type), {
            preserveState: true,
            preserveScroll: true,
        });
    }

    return (
        <>
            <Head title="Transaction sync" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="Transaction sync"
                    description="Copies transactions from one ESB connection to another: pull into the gateway, validate, then send."
                />

                {canRun && (
                    <PullForm
                        documentTypes={documentTypes}
                        connectionNames={connectionNames}
                        busy={busy}
                        readyCount={counts.ready ?? 0}
                        environment={environment}
                        sourceBranches={sourceBranches}
                    />
                )}

                <SelectFilterField
                    id="filter-type"
                    label="Document type"
                    anyLabel="All types"
                    options={documentTypes.map(({ value, label }) => ({
                        value,
                        label,
                    }))}
                    value={filters.type ?? ''}
                    onChange={(value) => {
                        filterBy(filters.status, value === '' ? null : value);
                    }}
                    className="w-56"
                />

                <nav
                    aria-label="Filter by sync status"
                    className="flex flex-wrap gap-2"
                >
                    <Button
                        size="sm"
                        variant={
                            filters.status === null ? 'default' : 'outline'
                        }
                        onClick={() => {
                            filterBy(null, filters.type);
                        }}
                    >
                        All
                    </Button>
                    {statuses.map((status) => (
                        <Button
                            key={status}
                            size="sm"
                            variant={
                                filters.status === status
                                    ? 'default'
                                    : 'outline'
                            }
                            onClick={() => {
                                filterBy(status, filters.type);
                            }}
                        >
                            {syncStatusLabel(status)} ({counts[status] ?? 0})
                        </Button>
                    ))}
                </nav>

                <DataTable
                    caption="Pulled documents"
                    columns={columns}
                    rows={documents.data}
                    rowKey={(document) => String(document.id)}
                    rowHref={(document) => transactionSyncShow(document.id).url}
                    empty={
                        filters.type === null && filters.status === null
                            ? 'Nothing has been pulled yet.'
                            : 'No pulled document matches these filters.'
                    }
                />

                <ListPagination
                    pagination={fromPaginator(documents)}
                    noun="documents"
                    onPageChange={(page) => {
                        router.get(
                            transactionSyncIndex().url,
                            {
                                ...query(filters.status, filters.type),
                                page,
                            },
                            { preserveScroll: true },
                        );
                    }}
                />

                <RunsTable runs={runs} />

                <p className="text-muted-foreground text-xs">
                    A stored copy is never edited. A send whose outcome is
                    unknown is never repeated on its own: settle it on the
                    document&apos;s page. See{' '}
                    <Link
                        href="/esb-connections"
                        className="underline underline-offset-2"
                    >
                        ESB connections
                    </Link>{' '}
                    to set up the target.
                </p>
            </div>
        </>
    );
}
