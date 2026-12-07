import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { DateRangeField } from '@/components/date-range-field';
import { ListPagination } from '@/components/list-pagination';
import { PageHeader } from '@/components/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
    show as transactionSyncShow,
    validate as transactionSyncValidate,
} from '@/routes/transaction-sync';

type Props = {
    documents: LaravelPaginator<SyncDocumentSummary>;
    counts: Record<string, number>;
    filters: { status: string | null };
    runs: SyncRunSummary[];
    busy: boolean;
    documentTypes: { value: string; label: string }[];
    connectionNames: string[];
    statuses: string[];
    canRun: boolean;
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

function PullForm({
    documentTypes,
    connectionNames,
    busy,
}: {
    documentTypes: Props['documentTypes'];
    connectionNames: string[];
    busy: boolean;
}) {
    const form = useForm({
        document_type: documentTypes[0]?.value ?? '',
        source_connection: 'default',
        target_connection:
            connectionNames.find((name) => name !== 'default') ?? '',
        date_from: '',
        date_to: '',
    });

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
                    product against the target by code. Nothing is written to
                    any ESB.
                </p>
            </div>

            <div className="flex flex-wrap items-end gap-4">
                <div className="grid gap-1.5">
                    <Label htmlFor="sync-type">Type</Label>
                    <Select
                        value={form.data.document_type}
                        onValueChange={(value) => {
                            form.setData('document_type', value);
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
                            form.setData('source_connection', value);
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

    function filterBy(status: string | null) {
        router.get(
            transactionSyncIndex().url,
            status === null ? {} : { status },
            { preserveState: true, preserveScroll: true },
        );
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
                    />
                )}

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
                            filterBy(null);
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
                                filterBy(status);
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
                    empty="Nothing has been pulled yet."
                />

                <ListPagination
                    pagination={fromPaginator(documents)}
                    noun="documents"
                    onPageChange={(page) => {
                        router.get(
                            transactionSyncIndex().url,
                            {
                                ...(filters.status === null
                                    ? {}
                                    : { status: filters.status }),
                                page,
                            },
                            { preserveScroll: true },
                        );
                    }}
                />

                <RunsTable runs={runs} />

                <p className="text-muted-foreground text-xs">
                    Copies are read-only. Sending to the target connection is
                    not available yet. See{' '}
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
