/**
 * Shapes and labels for the master sync screens
 * (App\Http\Controllers\MasterSync\MasterSyncController, ADR-036).
 */

export type MasterRecordSummary = {
    id: number;
    masterType: string;
    sourceConnection: string;
    targetConnection: string;
    sourceLabel: string;
    /** Null until the record has been compared with the target. */
    comparison: string | null;
    status: string;
    targetId: number | null;
    differenceCount: number;
    /** The actions the operator may choose now: 'create' and/or 'update'. */
    actions: string[];
    /** The comparison the list shows; a bulk send sends it back. */
    comparedHash: string | null;
    pulledAt: string | null;
};

export type MasterRunSummary = {
    id: number;
    step: string;
    masterType: string;
    sourceConnection: string;
    targetConnection: string;
    status: string;
    counts: Record<string, number>;
    stoppedReason: string | null;
    user: string | null;
    startedAt: string | null;
    finishedAt: string | null;
};

export type FieldDifference = {
    field: string;
    label: string;
    target: unknown;
    source: unknown;
};

/** Mirrors App\Sync\Masters\SyncMasterComparison, plus "not compared yet". */
const COMPARISON_LABEL: Record<string, string> = {
    new: 'New',
    different: 'Different',
    same: 'Same',
    ambiguous: 'Ambiguous',
    blocked: 'Blocked',
    pending: 'Not compared',
};

const COMPARISON_HELP: Record<string, string> = {
    new: 'Not in the target yet. Create is offered.',
    different:
        'In the target with the same key, but some fields differ. Update or Create is offered.',
    same: 'In the target and nothing differs. Nothing to do.',
    ambiguous:
        'The target has more than one record with this key. Leave one there, then compare again.',
    blocked: 'Cannot be sent. The reasons are on the record.',
    pending: 'Pulled but not compared with the target yet.',
};

export function comparisonLabel(comparison: string | null): string {
    return COMPARISON_LABEL[comparison ?? 'pending'] ?? comparison ?? '';
}

export function comparisonHelp(comparison: string | null): string {
    return COMPARISON_HELP[comparison ?? 'pending'] ?? '';
}

export function comparisonVariant(
    comparison: string | null,
): 'default' | 'secondary' | 'destructive' | 'outline' {
    if (comparison === 'new' || comparison === 'different') {
        return 'default';
    }

    if (comparison === 'ambiguous' || comparison === 'blocked') {
        return 'destructive';
    }

    return comparison === 'same' ? 'secondary' : 'outline';
}

/** Mirrors App\Sync\Masters\SyncMasterStatus. */
const STATUS_LABEL: Record<string, string> = {
    pulled: 'Pulled',
    compared: 'Compared',
    sending: 'Sending',
    synced: 'Synced',
    failed: 'Failed',
    unconfirmed: 'Unconfirmed',
};

export function masterStatusLabel(status: string): string {
    return STATUS_LABEL[status] ?? status;
}

export function masterStatusVariant(
    status: string,
): 'default' | 'secondary' | 'destructive' | 'outline' {
    if (status === 'synced') {
        return 'default';
    }

    if (status === 'failed' || status === 'unconfirmed') {
        return 'destructive';
    }

    return status === 'pulled' ? 'outline' : 'secondary';
}

export function displayValue(value: unknown): string {
    if (value === null || value === undefined || value === '') return '—';
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    if (typeof value === 'string' || typeof value === 'number') {
        return String(value);
    }

    return JSON.stringify(value);
}
