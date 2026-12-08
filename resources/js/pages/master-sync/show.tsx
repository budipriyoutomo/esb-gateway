import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { DetailSummary } from '@/components/detail-fields';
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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/format';
import {
    comparisonHelp,
    comparisonLabel,
    comparisonVariant,
    displayValue,
    masterStatusLabel,
    masterStatusVariant,
} from '@/lib/master-sync';
import type { FieldDifference, MasterRecordSummary } from '@/lib/master-sync';
import {
    index as masterSyncIndex,
    send as masterSyncSend,
    settle as masterSyncSettle,
} from '@/routes/master-sync';

type ActionOption = {
    action: string;
    label: string;
    description: string;
    warning: string | null;
};

type MasterEvent = {
    id: number;
    event: string;
    fromStatus: string | null;
    toStatus: string | null;
    user: string | null;
    runId: number | null;
    context: Record<string, unknown>;
    createdAt: string | null;
};

type Props = {
    record: MasterRecordSummary & {
        sourceKey: string;
        sourceId: number | null;
        payload: Record<string, unknown>;
        draft: Record<string, unknown> | null;
        targetSnapshot: Record<string, unknown> | null;
        differences: FieldDifference[];
        notes: string[];
        blockReasons: string[];
        comparedHash: string | null;
        lastError: string | null;
        chosenAction: string | null;
        comparedAt: string | null;
        sentAt: string | null;
    };
    actions: ActionOption[];
    events: MasterEvent[];
    canRun: boolean;
    environment: string;
};

const EVENT_LABEL: Record<string, string> = {
    pulled: 'Pulled from the source',
    repulled: 'Pulled again: the source changed',
    source_changed:
        'The source changed while a send was unsettled. The stored record was kept.',
    compared: 'Compared with the target',
    sent: 'Written to the target',
    failed: 'The target refused the write',
    unconfirmed:
        'Sent, but no clear answer came back: it may or may not have been written',
    marked_checked: 'Settled by hand: to be compared with the target again',
};

/**
 * One action, behind a confirmation that says exactly what it will do and
 * lists the fields it changes.
 */
function ActionButton({
    option,
    record,
    environment,
}: {
    option: ActionOption;
    record: Props['record'];
    environment: string;
}) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <Button
                type="button"
                variant={option.action === 'update' ? 'default' : 'outline'}
                onClick={() => {
                    setOpen(true);
                }}
            >
                {option.label}
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>
                            {option.label} ({environment})?
                        </DialogTitle>
                        <DialogDescription>
                            {option.description}
                        </DialogDescription>
                    </DialogHeader>
                    {option.action === 'update' &&
                        record.differences.length > 0 && (
                            <DifferencesTable
                                differences={record.differences}
                                target={record.targetConnection}
                                source={record.sourceConnection}
                            />
                        )}
                    {option.warning && (
                        <p className="border-destructive/30 bg-destructive/10 rounded-md border p-2 text-xs">
                            {option.warning}
                        </p>
                    )}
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
                                    masterSyncSend(record.id).url,
                                    {
                                        action: option.action,
                                        compared_hash: record.comparedHash,
                                    },
                                    { preserveScroll: true },
                                );
                            }}
                        >
                            Yes, {option.label.toLowerCase()}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

function DifferencesTable({
    differences,
    target,
    source,
}: {
    differences: FieldDifference[];
    target: string;
    source: string;
}) {
    return (
        <div className="overflow-x-auto rounded-xl border">
            <Table aria-label="Fields that change">
                <TableHeader>
                    <TableRow>
                        <TableHead className="text-xs">Field</TableHead>
                        <TableHead className="text-xs">
                            Now in {target}
                        </TableHead>
                        <TableHead className="text-xs">
                            Becomes (from {source})
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {differences.map((difference) => (
                        <TableRow key={difference.field}>
                            <TableCell className="text-xs font-medium">
                                {difference.label}
                            </TableCell>
                            <TableCell className="text-muted-foreground text-xs line-through">
                                {displayValue(difference.target)}
                            </TableCell>
                            <TableCell className="text-xs">
                                {displayValue(difference.source)}
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}

/** Source and target side by side, field by field. */
function SideBySide({ record }: { record: Props['record'] }) {
    const source = record.draft ?? record.payload;
    const target = record.targetSnapshot;
    const changed = new Set(record.differences.map((d) => d.field));
    const fields = Array.from(
        new Set([...Object.keys(source), ...Object.keys(target ?? {})]),
    );

    return (
        <section aria-label="Source and target" className="grid gap-2">
            <h2 className="text-sm font-medium">
                {record.sourceConnection} and {record.targetConnection}
            </h2>
            <div className="overflow-x-auto rounded-xl border">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead className="text-xs">Field</TableHead>
                            <TableHead className="text-xs">
                                In {record.sourceConnection}
                                {record.draft !== null &&
                                    ' (as it would be sent)'}
                            </TableHead>
                            <TableHead className="text-xs">
                                In {record.targetConnection}
                                {record.targetId !== null &&
                                    ` (id ${String(record.targetId)})`}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {fields.map((field) => (
                            <TableRow
                                key={field}
                                className={
                                    changed.has(field)
                                        ? 'bg-amber-50 dark:bg-amber-950/30'
                                        : undefined
                                }
                            >
                                <TableCell className="text-xs font-medium">
                                    {field}
                                    {changed.has(field) && ' (differs)'}
                                </TableCell>
                                <TableCell className="text-xs">
                                    {displayValue(source[field])}
                                </TableCell>
                                <TableCell className="text-xs">
                                    {target === null
                                        ? 'not in the target'
                                        : displayValue(target[field])}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </div>
        </section>
    );
}

export default function MasterSyncShow({
    record,
    actions,
    events,
    canRun,
    environment,
}: Props) {
    return (
        <>
            <Head title={`Master sync ${record.sourceLabel}`} />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title={record.sourceLabel}
                    description={`A record pulled from ${record.sourceConnection}, compared with ${record.targetConnection} by its key.`}
                />

                <Link
                    href={
                        masterSyncIndex({ query: { type: record.masterType } })
                            .url
                    }
                    className="text-muted-foreground text-sm underline underline-offset-2"
                >
                    Back to master sync
                </Link>

                <DetailSummary
                    label="Sync summary"
                    items={[
                        {
                            label: 'In the target',
                            value: (
                                <Badge
                                    variant={comparisonVariant(
                                        record.comparison,
                                    )}
                                >
                                    {comparisonLabel(record.comparison)}
                                </Badge>
                            ),
                        },
                        {
                            label: 'Sync status',
                            value: (
                                <Badge
                                    variant={masterStatusVariant(record.status)}
                                >
                                    {masterStatusLabel(record.status)}
                                </Badge>
                            ),
                        },
                        {
                            label: 'From → to',
                            value: `${record.sourceConnection} → ${record.targetConnection}`,
                        },
                        { label: 'Matched on', value: record.sourceKey },
                        {
                            label: 'Target id',
                            value:
                                record.targetId === null
                                    ? '—'
                                    : String(record.targetId),
                        },
                        {
                            label: 'Compared',
                            value: formatDateTime(record.comparedAt),
                        },
                    ]}
                />

                <p className="text-sm">{comparisonHelp(record.comparison)}</p>

                {record.blockReasons.length > 0 && (
                    <ul className="text-destructive list-disc pl-5 text-sm">
                        {record.blockReasons.map((reason) => (
                            <li key={reason}>{reason}</li>
                        ))}
                    </ul>
                )}

                {record.notes.length > 0 && (
                    <ul className="text-muted-foreground list-disc pl-5 text-sm">
                        {record.notes.map((note) => (
                            <li key={note}>{note}</li>
                        ))}
                    </ul>
                )}

                {record.lastError && (
                    <p className="text-destructive text-sm">
                        {record.lastError}
                    </p>
                )}

                {canRun && actions.length > 0 && (
                    <section
                        aria-label="Choose an action"
                        className="grid gap-3 rounded-xl border p-4"
                    >
                        <h2 className="text-sm font-medium">
                            What should happen in {record.targetConnection}?
                        </h2>
                        <ul className="grid gap-2 text-xs">
                            {actions.map((option) => (
                                <li key={option.action}>
                                    <span className="font-medium">
                                        {option.label}:
                                    </span>{' '}
                                    {option.description}
                                    {option.warning && (
                                        <span className="text-destructive">
                                            {' '}
                                            {option.warning}
                                        </span>
                                    )}
                                </li>
                            ))}
                        </ul>
                        <div className="flex flex-wrap gap-2">
                            {actions.map((option) => (
                                <ActionButton
                                    key={option.action}
                                    option={option}
                                    record={record}
                                    environment={environment}
                                />
                            ))}
                        </div>
                    </section>
                )}

                {canRun && record.status === 'unconfirmed' && (
                    <section
                        aria-label="Settle this send"
                        className="grid gap-3 rounded-xl border p-4"
                    >
                        <p className="text-xs">
                            Look in {record.targetConnection} for “
                            {record.sourceLabel}”. When you have checked,
                            compare it again: the comparison shows whether the
                            write happened. It is not sent again until then.
                        </p>
                        <div>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => {
                                    router.post(
                                        masterSyncSettle(record.id).url,
                                        {},
                                        { preserveScroll: true },
                                    );
                                }}
                            >
                                I have checked {record.targetConnection}
                            </Button>
                        </div>
                    </section>
                )}

                {record.differences.length > 0 && (
                    <section
                        aria-label="Fields that differ"
                        className="grid gap-2"
                    >
                        <h2 className="text-sm font-medium">
                            Fields an update would change
                        </h2>
                        <DifferencesTable
                            differences={record.differences}
                            target={record.targetConnection}
                            source={record.sourceConnection}
                        />
                    </section>
                )}

                <SideBySide record={record} />

                <section aria-label="History" className="grid gap-2">
                    <h2 className="text-sm font-medium">History</h2>
                    <ol className="grid gap-2">
                        {events.map((event) => (
                            <li
                                key={event.id}
                                className="rounded-xl border p-3 text-xs"
                            >
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium">
                                        {EVENT_LABEL[event.event] ??
                                            event.event}
                                    </span>
                                    {event.toStatus && (
                                        <Badge
                                            variant={masterStatusVariant(
                                                event.toStatus,
                                            )}
                                        >
                                            {masterStatusLabel(event.toStatus)}
                                        </Badge>
                                    )}
                                    {typeof event.context.action ===
                                        'string' && (
                                        <span className="text-muted-foreground">
                                            {event.context.action}
                                        </span>
                                    )}
                                </div>
                                {typeof event.context.reason === 'string' && (
                                    <p className="text-destructive mt-1">
                                        {event.context.reason}
                                    </p>
                                )}
                                <p className="text-muted-foreground mt-1">
                                    {event.user ?? 'System'},{' '}
                                    {formatDateTime(event.createdAt)}
                                    {event.runId !== null &&
                                        ` (run ${String(event.runId)})`}
                                </p>
                            </li>
                        ))}
                    </ol>
                </section>
            </div>
        </>
    );
}
