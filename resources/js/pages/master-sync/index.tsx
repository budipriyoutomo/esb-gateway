import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { ListPagination } from '@/components/list-pagination';
import { PageHeader } from '@/components/page-header';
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
    sendMany as masterSyncSendMany,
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
    environment: string;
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
                    and choose Create or Update yourself, or tick several and
                    create (or update) them together.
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

type BulkAction = 'create' | 'update';

/**
 * The action a bulk send may take for a record: Create for one the target
 * lacks, Update for one that differs. A create next to a matching target
 * record is chosen on the record's own page.
 */
function bulkActionOf(record: MasterRecordSummary): BulkAction | null {
    if (record.comparedHash === null) {
        return null;
    }

    if (record.comparison === 'new' && record.actions.includes('create')) {
        return 'create';
    }

    if (
        record.comparison === 'different' &&
        record.actions.includes('update')
    ) {
        return 'update';
    }

    return null;
}

const BULK_TEXT: Record<
    BulkAction,
    { verb: string; describe: (target: string, source: string) => string }
> = {
    create: {
        verb: 'Create',
        describe: (target, source) =>
            `Creates each record below in ${target} with the data from ${source}.`,
    },
    update: {
        verb: 'Update',
        describe: (target, source) =>
            `Overwrites the matching record in ${target} for each record below with the data from ${source}; only the fields that differ change. Open a record to see its fields.`,
    },
};

function BulkSend({
    action,
    records,
    type,
    environment,
    onSent,
}: {
    action: BulkAction;
    records: MasterRecordSummary[];
    type: string;
    environment: string;
    onSent: () => void;
}) {
    const [open, setOpen] = useState(false);
    const first = records[0];

    if (first === undefined) {
        return null;
    }

    const text = BULK_TEXT[action];
    const count = String(records.length);

    return (
        <>
            <Button
                type="button"
                size="sm"
                variant={action === 'update' ? 'default' : 'outline'}
                onClick={() => {
                    setOpen(true);
                }}
            >
                {text.verb} {count} in {first.targetConnection}
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {text.verb} {count} in {first.targetConnection} (
                            {environment})?
                        </DialogTitle>
                        <DialogDescription>
                            {text.describe(
                                first.targetConnection,
                                first.sourceConnection,
                            )}{' '}
                            Each record is compared again first; one that
                            changed since this list was shown is skipped. The
                            sends stop at the first one whose outcome is not
                            known.
                        </DialogDescription>
                    </DialogHeader>
                    <ul className="max-h-60 list-disc overflow-y-auto pl-5 text-xs">
                        {records.map((record) => (
                            <li key={record.id}>{record.sourceLabel}</li>
                        ))}
                    </ul>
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
                                router.post(
                                    masterSyncSendMany().url,
                                    {
                                        master_type: type,
                                        source_connection:
                                            first.sourceConnection,
                                        target_connection:
                                            first.targetConnection,
                                        action,
                                        records: records.map((record) => ({
                                            id: record.id,
                                            compared_hash: record.comparedHash,
                                        })),
                                    },
                                    { preserveScroll: true, onSuccess: onSent },
                                );
                            }}
                        >
                            Yes, {text.verb.toLowerCase()} {count}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

function BulkBar({
    ticked,
    type,
    environment,
    onClear,
}: {
    ticked: MasterRecordSummary[];
    type: string;
    environment: string;
    onClear: () => void;
}) {
    if (ticked.length === 0) {
        return null;
    }

    const pairs = new Set(
        ticked.map(
            (record) => `${record.sourceConnection}→${record.targetConnection}`,
        ),
    );
    const creates = ticked.filter(
        (record) => bulkActionOf(record) === 'create',
    );
    const updates = ticked.filter(
        (record) => bulkActionOf(record) === 'update',
    );

    return (
        <section
            aria-label="Send ticked records"
            className="bg-card flex flex-wrap items-center gap-3 rounded-xl border p-3 text-xs"
        >
            <span className="font-medium">{String(ticked.length)} ticked</span>
            {pairs.size > 1 ? (
                <p className="text-destructive">
                    Tick records of one connection pair at a time.
                </p>
            ) : (
                <>
                    {creates.length > 0 && (
                        <BulkSend
                            action="create"
                            records={creates}
                            type={type}
                            environment={environment}
                            onSent={onClear}
                        />
                    )}
                    {updates.length > 0 && (
                        <BulkSend
                            action="update"
                            records={updates}
                            type={type}
                            environment={environment}
                            onSent={onClear}
                        />
                    )}
                </>
            )}
            <Button type="button" size="sm" variant="ghost" onClick={onClear}>
                Clear
            </Button>
        </section>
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
    environment,
}: Props) {
    const [tickedIds, setTickedIds] = useState<number[]>([]);

    // A record the list no longer shows (another page, a filter, a reload)
    // is no longer ticked.
    const ticked = records.data.filter((record) =>
        tickedIds.includes(record.id),
    );

    const tableColumns = useMemo<DataTableColumn<MasterRecordSummary>[]>(() => {
        if (!canRun) {
            return columns;
        }

        return [
            {
                key: 'tick',
                header: 'Tick',
                cell: (record) =>
                    bulkActionOf(record) === null ? null : (
                        <Checkbox
                            aria-label={`Tick ${record.sourceLabel}`}
                            checked={tickedIds.includes(record.id)}
                            onCheckedChange={(checked) => {
                                setTickedIds((current) =>
                                    checked === true
                                        ? [...current, record.id]
                                        : current.filter(
                                              (id) => id !== record.id,
                                          ),
                                );
                            }}
                        />
                    ),
            },
            ...columns,
        ];
    }, [canRun, tickedIds]);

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

                <div className="grid gap-1.5">
                    <Label htmlFor="filter-master-type">Master type</Label>
                    <Select
                        value={filters.type}
                        onValueChange={(value) => {
                            // Comparison counts are per type, so the
                            // comparison filter starts over.
                            router.get(
                                masterSyncIndex().url,
                                { type: value },
                                { preserveScroll: true },
                            );
                        }}
                    >
                        <SelectTrigger id="filter-master-type" className="w-56">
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

                {canRun && (
                    <BulkBar
                        ticked={ticked}
                        type={filters.type}
                        environment={environment}
                        onClear={() => {
                            setTickedIds([]);
                        }}
                    />
                )}

                <DataTable
                    caption="Pulled master records"
                    columns={tableColumns}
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
