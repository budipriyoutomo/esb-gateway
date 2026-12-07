/**
 * Shapes and labels for the transaction sync screens
 * (App\Http\Controllers\TransactionSync\TransactionSyncController).
 */

export type SyncDocumentSummary = {
    id: number;
    documentType: string;
    sourceConnection: string;
    targetConnection: string;
    sourceNumber: string;
    sourceDate: string | null;
    sourceBranchName: string | null;
    sourceStatusName: string | null;
    status: string;
    targetNumber: string | null;
    pulledAt: string | null;
};

export type SyncRunSummary = {
    id: number;
    step: string;
    documentType: string;
    sourceConnection: string;
    targetConnection: string;
    /** A pull has the period and branches; a validation, refresh_mapping. */
    filters: {
        date_from?: string;
        date_to?: string;
        branch_ids?: number[];
        refresh_mapping?: boolean;
    };
    status: string;
    counts: Record<string, number>;
    stoppedReason: string | null;
    user: string | null;
    startedAt: string | null;
    finishedAt: string | null;
};

/** Mirrors App\Sync\SyncDocumentStatus. */
const STATUS_LABEL: Record<string, string> = {
    pulled: 'Pulled',
    ready: 'Ready',
    blocked: 'Blocked',
    sending: 'Sending',
    synced: 'Synced',
    failed: 'Failed',
    unconfirmed: 'Unconfirmed',
    approved: 'Approved',
    changed_at_source: 'Changed at source',
};

export function syncStatusLabel(status: string): string {
    return STATUS_LABEL[status] ?? status;
}

/**
 * Red for what needs a person (blocked, failed, unconfirmed, changed after
 * sending), the primary colour for done, grey for in between.
 */
export function syncStatusVariant(
    status: string,
): 'default' | 'secondary' | 'destructive' | 'outline' {
    if (status === 'synced' || status === 'approved') {
        return 'default';
    }

    if (
        status === 'blocked' ||
        status === 'failed' ||
        status === 'unconfirmed' ||
        status === 'changed_at_source'
    ) {
        return 'destructive';
    }

    return status === 'pulled' ? 'outline' : 'secondary';
}
