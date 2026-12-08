import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import {
    DetailField,
    DetailFields,
    DetailSummary,
} from '@/components/detail-fields';
import { PageHeader } from '@/components/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDate, formatDateTime } from '@/lib/format';
import { syncStatusLabel, syncStatusVariant } from '@/lib/transaction-sync';
import type { SyncDocumentSummary } from '@/lib/transaction-sync';
import {
    index as transactionSyncIndex,
    markNotSent as transactionSyncMarkNotSent,
    markSent as transactionSyncMarkSent,
} from '@/routes/transaction-sync';

type Scalar = string | number | boolean | null;

type SyncEvent = {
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
    document: SyncDocumentSummary & {
        payload: Record<string, unknown>;
        resolvedPayload: Record<string, unknown> | null;
        payloadHash: string;
        latestSourceHash: string | null;
        blockReasons: string[];
        lastError: string | null;
        validatedAt: string | null;
        sentAt: string | null;
    };
    events: SyncEvent[];
    canRun: boolean;
};

const EVENT_LABEL: Record<string, string> = {
    pulled: 'Pulled from the source',
    repulled: 'Pulled again: the source changed before anything was sent',
    source_changed:
        'The source changed after this copy was sent (or while a send was unsettled). The stored copy was kept.',
    validated: 'Validated against the target',
    sent: 'Created in the target',
    failed: 'The target refused the create',
    unconfirmed:
        'Sent, but no clear answer came back: it may or may not exist in the target',
    approved: 'Authorized in the target, as at the source',
    approve_failed: 'Created, but the target refused to authorize it',
    approve_unconfirmed: 'Created; whether the target authorized it is unknown',
    marked_sent: 'Settled by hand: found in the target',
    marked_not_sent: 'Settled by hand: not in the target, may be sent again',
};

/**
 * A send whose outcome is unknown is never repeated on its own. Whoever may
 * run a sync looks in the target (the notes carry "[SYNC …]") and says what
 * they found.
 */
function SettleUnconfirmed({
    documentId,
    target,
}: {
    documentId: number;
    target: string;
}) {
    const [number, setNumber] = useState('');
    const [messages, setMessages] = useState<string[]>([]);
    const options = {
        preserveScroll: true,
        onStart: () => {
            setMessages([]);
        },
        onError: (errors: Record<string, string>) => {
            setMessages(Object.values(errors));
        },
    };

    return (
        <section
            aria-label="Settle this send"
            className="grid gap-3 rounded-xl border p-4"
        >
            <div>
                <h2 className="text-sm font-medium">Settle this send</h2>
                <p className="text-muted-foreground text-xs">
                    Look in {target} for a purchase request whose notes carry
                    this document&apos;s sync marker. It is not sent again until
                    you say what you found.
                </p>
            </div>
            <div className="flex flex-wrap items-end gap-2">
                <div className="grid gap-1.5">
                    <Label htmlFor="sync-target-number">
                        Number in {target}
                    </Label>
                    <Input
                        id="sync-target-number"
                        className="w-56 font-mono"
                        value={number}
                        onChange={(event) => {
                            setNumber(event.target.value);
                        }}
                    />
                </div>
                <Button
                    size="sm"
                    disabled={number.trim() === ''}
                    onClick={() => {
                        router.post(
                            transactionSyncMarkSent(documentId).url,
                            { target_number: number.trim() },
                            options,
                        );
                    }}
                >
                    It is in {target}
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => {
                        router.post(
                            transactionSyncMarkNotSent(documentId).url,
                            {},
                            options,
                        );
                    }}
                >
                    Not in {target}, send again
                </Button>
            </div>
            {messages.length > 0 && (
                <ul className="text-destructive list-disc pl-5 text-xs">
                    {messages.map((message) => (
                        <li key={message}>{message}</li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function isScalar(value: unknown): value is Scalar {
    return (
        value === null ||
        typeof value === 'string' ||
        typeof value === 'number' ||
        typeof value === 'boolean'
    );
}

function display(value: Scalar): string {
    if (value === null || value === '') return '—';
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';

    return String(value);
}

/** Header fields are the payload's scalar fields, in the order it has them. */
function headerFields(payload: Record<string, unknown>): [string, Scalar][] {
    return Object.entries(payload).filter((entry): entry is [string, Scalar] =>
        isScalar(entry[1]),
    );
}

/** The payload's lists of records, e.g. `lines`. */
function recordLists(
    payload: Record<string, unknown>,
): [string, Record<string, unknown>[]][] {
    return Object.entries(payload).filter(
        (entry): entry is [string, Record<string, unknown>[]] =>
            Array.isArray(entry[1]) &&
            entry[1].length > 0 &&
            entry[1].every((item) => typeof item === 'object' && item !== null),
    );
}

function RecordTable({
    name,
    rows,
}: {
    name: string;
    rows: Record<string, unknown>[];
}) {
    const keys = Array.from(
        new Set(rows.flatMap((row) => Object.keys(row))),
    ).filter((key) => rows.some((row) => isScalar(row[key])));

    return (
        <section aria-label={name} className="grid gap-2">
            <h2 className="text-sm font-medium capitalize">{name}</h2>
            <div className="overflow-x-auto rounded-xl border">
                <Table>
                    <TableHeader>
                        <TableRow>
                            {keys.map((key) => (
                                <TableHead key={key} className="text-xs">
                                    {key}
                                </TableHead>
                            ))}
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rows.map((row, index) => (
                            <TableRow key={index}>
                                {keys.map((key) => (
                                    <TableCell key={key} className="text-xs">
                                        {isScalar(row[key])
                                            ? display(row[key])
                                            : '…'}
                                    </TableCell>
                                ))}
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </div>
        </section>
    );
}

export default function TransactionSyncShow({
    document,
    events,
    canRun,
}: Props) {
    return (
        <>
            <Head title={`Sync ${document.sourceNumber}`} />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title={document.sourceNumber}
                    description="A read-only copy pulled from the source connection. The target is sent this document with its ids matched to the target's own."
                />

                <Link
                    href={transactionSyncIndex().url}
                    className="text-muted-foreground text-sm underline underline-offset-2"
                >
                    Back to transaction sync
                </Link>

                <DetailSummary
                    label="Sync summary"
                    items={[
                        {
                            label: 'Sync status',
                            value: (
                                <Badge
                                    variant={syncStatusVariant(document.status)}
                                >
                                    {syncStatusLabel(document.status)}
                                </Badge>
                            ),
                        },
                        {
                            label: 'From → to',
                            value: `${document.sourceConnection} → ${document.targetConnection}`,
                        },
                        {
                            label: 'Status at source',
                            value: document.sourceStatusName ?? '—',
                        },
                        {
                            label: 'Date',
                            value: formatDate(document.sourceDate),
                        },
                        {
                            label: 'Branch',
                            value: document.sourceBranchName ?? '—',
                        },
                        {
                            label: 'Target number',
                            value: document.targetNumber ?? '—',
                        },
                        {
                            label: 'Pulled',
                            value: formatDateTime(document.pulledAt),
                        },
                    ]}
                />

                {document.status === 'changed_at_source' && (
                    <p className="border-destructive/30 bg-destructive/10 rounded-xl border p-3 text-sm">
                        The source changed after this copy was sent. The copy
                        below is what the target received; the newer version is
                        in the history.
                    </p>
                )}

                {document.blockReasons.length > 0 && (
                    <ul className="text-destructive list-disc pl-5 text-sm">
                        {document.blockReasons.map((reason) => (
                            <li key={reason}>{reason}</li>
                        ))}
                    </ul>
                )}

                {document.lastError && (
                    <p className="text-destructive text-sm">
                        {document.lastError}
                    </p>
                )}

                {document.status === 'unconfirmed' && canRun && (
                    <SettleUnconfirmed
                        documentId={document.id}
                        target={document.targetConnection}
                    />
                )}

                {document.resolvedPayload !== null && (
                    <section
                        aria-label="What the target will receive"
                        className="grid gap-2"
                    >
                        <h2 className="text-sm font-medium">
                            What {document.targetConnection} will receive
                        </h2>
                        <p className="text-muted-foreground text-xs">
                            The same document, with every id matched to{' '}
                            {document.targetConnection}&apos;s own by code.
                            Validated {formatDateTime(document.validatedAt)}.
                        </p>
                        <DetailFields>
                            {headerFields(document.resolvedPayload).map(
                                ([key, value]) => (
                                    <DetailField
                                        key={key}
                                        label={key}
                                        value={display(value)}
                                    />
                                ),
                            )}
                        </DetailFields>
                        {recordLists(document.resolvedPayload).map(
                            ([name, rows]) => (
                                <RecordTable
                                    key={name}
                                    name={`${name} to send`}
                                    rows={rows}
                                />
                            ),
                        )}
                    </section>
                )}

                <section aria-label="Document" className="grid gap-2">
                    <h2 className="text-sm font-medium">
                        Document as pulled from {document.sourceConnection}
                    </h2>
                    <DetailFields>
                        {headerFields(document.payload).map(([key, value]) => (
                            <DetailField
                                key={key}
                                label={key}
                                value={display(value)}
                            />
                        ))}
                    </DetailFields>
                </section>

                {recordLists(document.payload).map(([name, rows]) => (
                    <RecordTable key={name} name={name} rows={rows} />
                ))}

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
                                            variant={syncStatusVariant(
                                                event.toStatus,
                                            )}
                                        >
                                            {syncStatusLabel(event.toStatus)}
                                        </Badge>
                                    )}
                                </div>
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

                <p className="text-muted-foreground font-mono text-xs break-all">
                    Content hash {document.payloadHash}
                </p>
            </div>
        </>
    );
}
