import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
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
import { formatDateTime } from '@/lib/format';
import {
    comparisonHelp,
    comparisonLabel,
    comparisonVariant,
    masterStatusLabel,
    masterStatusVariant,
} from '@/lib/master-sync';
import type { MasterRecordSummary, MasterRunSummary } from '@/lib/master-sync';
import { fromPaginator } from '@/lib/pagination';
import type { LaravelPaginator } from '@/lib/pagination';
import {
    compare as masterSyncCompare,
    index as masterSyncIndex,
    pull as masterSyncPull,
    show as masterSyncShow,
} from '@/routes/master-sync';

type Props = {
    records: LaravelPaginator<MasterRecordSummary>;
    counts: Record<string, number>;
    filters: { type: string; comparison: string | null };
    runs: MasterRunSummary[];
    busy: boolean;
    masterTypes: { value: string; label: string }[];
    connectionNames: string[];
    canRun: boolean;
};

const POLL_MS = 3000;

const COMPARISONS = [
    'new',
    'different',
    'same',
    'ambiguous',
    'blocked',
    'pending',
];

const ACTION_LABEL: Record<string, string> = {
    create: 'Create',
    update: 'Update',
};

const columns: DataTableColumn<MasterRecordSummary>[] = [
    {
        key: 'label',
        header: 'Source record',
        cell: (record) => (
            <Link
                href={masterSyncShow(record.id).url}
                className="underline-offset-2 hover:underline"
            >
                {record.sourceLabel}
            </Link>
        ),
    },
    {
        key: 'route',
        header: 'From → to',
        className: 'text-muted-foreground font-mono text-xs',
        cell: (record) =>
            `${record.sourceConnection} → ${record.targetConnection}`,
    },
    {
        key: 'comparison',
        header: 'In the target',
        cell: (record) => (
            <Badge
                variant={comparisonVariant(record.comparison)}
                title={comparisonHelp(record.comparison)}
            >
                {comparisonLabel(record.comparison)}
            </Badge>
        ),
    },
    {
        key: 'changes',
        header: 'Fields that differ',
        className: 'text-xs',
        cell: (record) =>
            record.comparison === 'different'
                ? String(record.differenceCount)
                : '—',
    },
    {
        key: 'targetId',
        header: 'Target id',
        className: 'font-mono text-xs',
        cell: (record) =>
            record.targetId === null ? '—' : String(record.targetId),
    },
    {
        key: 'status',
        header: 'Sync status',
        cell: (record) => (
            <Badge variant={masterStatusVariant(record.status)}>
                {masterStatusLabel(record.status)}
            </Badge>
        ),
    },
    {
        key: 'actions',
        header: 'You can',
        className: 'text-xs',
        cell: (record) =>
            record.actions.length === 0
                ? '—'
                : record.actions
                      .map((action) => ACTION_LABEL[action] ?? action)
                      .join(' or '),
    },
];

function PairForm({
    type,
    masterTypes,
    connectionNames,
    busy,
}: {
    type: string;
    masterTypes: Props['masterTypes'];
    connectionNames: string[];
    busy: boolean;
}) {
    const form = useForm({
        master_type: type,
        source_connection: 'default',
        target_connection:
            connectionNames.find((name) => name !== 'default') ?? '',
    });

    const targets = connectionNames.filter(
        (name) => name !== form.data.source_connection,
    );

    function submit(event: React.FormEvent) {
        event.preventDefault();
        form.post(masterSyncPull().url, { preserveScroll: true });
    }

    return (
        <form
            onSubmit={submit}
            aria-label="Pull master data"
            className="bg-card grid gap-4 rounded-xl border p-4"
        >
            <div>
                <h2 className="text-sm font-medium">Pull master data</h2>
                <p className="text-muted-foreground text-xs">
                    Pull reads every record of the type from the source
                    connection, then compares each with the target by its key
                    (code or name). Nothing is written. You then open a record
                    and choose Create or Update yourself.
                </p>
            </div>

            <div className="flex flex-wrap items-end gap-4">
                <div className="grid gap-1.5">
                    <Label htmlFor="master-type">Type</Label>
                    <Select
                        value={form.data.master_type}
                        onValueChange={(value) => {
                            router.get(
                                masterSyncIndex().url,
                                { type: value },
                                { preserveScroll: true },
                            );
                        }}
                    >
                        <SelectTrigger id="master-type" className="w-52">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {masterTypes.map((option) => (
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                <div className="grid gap-1.5">
                    <Label htmlFor="master-source">From connection</Label>
                    <Select
                        value={form.data.source_connection}
                        onValueChange={(value) => {
                            form.setData('source_connection', value);
                        }}
                    >
                        <SelectTrigger id="master-source" className="w-40">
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
                    <Label htmlFor="master-target">To connection</Label>
                    <Select
                        value={form.data.target_connection}
                        onValueChange={(value) => {
                            form.setData('target_connection', value);
                        }}
                    >
                        <SelectTrigger id="master-target" className="w-40">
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

                <Button type="submit" disabled={form.processing || busy}>
                    {busy ? 'A run is going…' : 'Pull and compare'}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    disabled={busy || form.data.target_connection === ''}
                    onClick={() => {
                        router.post(masterSyncCompare().url, form.data, {
                            preserveScroll: true,
                        });
                    }}
                >
                    Compare again
                </Button>
            </div>

            {targets.length === 0 && (
                <p className="text-muted-foreground text-xs">
                    There is no other connection to compare with yet. Add one
                    (for example <code>db2</code>) on the ESB connections
                    screen.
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

function RunsList({ runs }: { runs: MasterRunSummary[] }) {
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

export default function MasterSyncIndex({
    records,
    counts,
    filters,
    runs,
    busy,
    masterTypes,
    connectionNames,
    canRun,
}: Props) {
    useEffect(() => {
        if (!busy) {
            return;
        }

        const timer = window.setInterval(() => {
            router.reload({ only: ['records', 'counts', 'runs', 'busy'] });
        }, POLL_MS);

        return () => {
            window.clearInterval(timer);
        };
    }, [busy]);

    function filterBy(comparison: string | null) {
        router.get(
            masterSyncIndex().url,
            comparison === null
                ? { type: filters.type }
                : { type: filters.type, comparison },
            { preserveState: true, preserveScroll: true },
        );
    }

    return (
        <>
            <Head title="Master sync" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="Master sync"
                    description="Copies master data from one ESB connection to another. You choose, record by record, whether to create it in the target or update the matching one."
                />

                {canRun && (
                    <PairForm
                        key={filters.type}
                        type={filters.type}
                        masterTypes={masterTypes}
                        connectionNames={connectionNames}
                        busy={busy}
                    />
                )}

                <nav
                    aria-label="Filter by comparison"
                    className="flex flex-wrap gap-2"
                >
                    <Button
                        size="sm"
                        variant={
                            filters.comparison === null ? 'default' : 'outline'
                        }
                        onClick={() => {
                            filterBy(null);
                        }}
                    >
                        All
                    </Button>
                    {COMPARISONS.map((comparison) => (
                        <Button
                            key={comparison}
                            size="sm"
                            title={comparisonHelp(comparison)}
                            variant={
                                filters.comparison === comparison
                                    ? 'default'
                                    : 'outline'
                            }
                            onClick={() => {
                                filterBy(comparison);
                            }}
                        >
                            {comparisonLabel(
                                comparison === 'pending' ? null : comparison,
                            )}{' '}
                            ({counts[comparison] ?? 0})
                        </Button>
                    ))}
                </nav>

                <DataTable
                    caption="Pulled master records"
                    columns={columns}
                    rows={records.data}
                    rowKey={(record) => String(record.id)}
                    rowHref={(record) => masterSyncShow(record.id).url}
                    empty="Nothing has been pulled for this type yet."
                />

                <ListPagination
                    pagination={fromPaginator(records)}
                    noun="records"
                    onPageChange={(page) => {
                        router.get(
                            masterSyncIndex().url,
                            {
                                type: filters.type,
                                ...(filters.comparison === null
                                    ? {}
                                    : { comparison: filters.comparison }),
                                page,
                            },
                            { preserveScroll: true },
                        );
                    }}
                />

                <RunsList runs={runs} />

                <p className="text-muted-foreground text-xs">
                    Nothing in the target is ever deleted, deactivated or
                    restored by the sync. A send whose outcome is unknown is
                    never repeated on its own: settle it on the record&apos;s
                    page.
                </p>
            </div>
        </>
    );
}
