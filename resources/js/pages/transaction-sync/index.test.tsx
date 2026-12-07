import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import type { SyncDocumentSummary } from '@/lib/transaction-sync';
import TransactionSyncIndex from '@/pages/transaction-sync/index';

afterEach(() => {
    vi.restoreAllMocks();
});

const document: SyncDocumentSummary = {
    id: 7,
    documentType: 'purchase-request',
    sourceConnection: 'default',
    targetConnection: 'db2',
    sourceNumber: 'PR202603260005',
    sourceDate: '2026-03-26',
    sourceBranchName: 'Outlet Senopati',
    sourceStatusName: 'Authorized',
    status: 'changed_at_source',
    targetNumber: 'PR-DB2-0001',
    pulledAt: '2026-12-07T03:00:00+00:00',
};

function renderPage(
    overrides: Partial<Parameters<typeof TransactionSyncIndex>[0]> = {},
) {
    return render(
        <TransactionSyncIndex
            documents={{
                data: [document],
                current_page: 1,
                last_page: 1,
                per_page: 50,
                total: 1,
            }}
            counts={{ pulled: 0, changed_at_source: 1 }}
            filters={{ status: null }}
            runs={[]}
            busy={false}
            documentTypes={[
                { value: 'purchase-request', label: 'Purchase request' },
            ]}
            connectionNames={['default', 'db2']}
            statuses={['pulled', 'changed_at_source']}
            canRun
            {...overrides}
        />,
    );
}

describe('Transaction sync', () => {
    it('lists each pulled document with its route and both statuses', () => {
        renderPage();

        expect(
            screen.getByRole('link', { name: 'PR202603260005' }),
        ).toBeVisible();
        expect(screen.getByText('default → db2')).toBeVisible();
        expect(screen.getByText('Authorized')).toBeVisible();
        expect(screen.getByText('PR-DB2-0001')).toBeVisible();
        expect(
            screen.getByRole('button', { name: 'Changed at source (1)' }),
        ).toBeVisible();
    });

    it('offers the pull form only to whoever may run a sync', () => {
        const { rerender } = renderPage({ canRun: false });

        expect(
            screen.queryByRole('form', { name: 'Pull transactions' }),
        ).not.toBeInTheDocument();

        rerender(
            <TransactionSyncIndex
                documents={{
                    data: [],
                    current_page: 1,
                    last_page: 1,
                    per_page: 50,
                    total: 0,
                }}
                counts={{}}
                filters={{ status: null }}
                runs={[]}
                busy={false}
                documentTypes={[
                    { value: 'purchase-request', label: 'Purchase request' },
                ]}
                connectionNames={['default', 'db2']}
                statuses={[]}
                canRun
            />,
        );

        expect(
            screen.getByRole('form', { name: 'Pull transactions' }),
        ).toBeVisible();
    });

    it('says where to add a target when there is only the default connection', () => {
        renderPage({ connectionNames: ['default'] });

        expect(
            screen.getByText(/There is no other connection to send to yet/),
        ).toBeVisible();
    });

    it('holds the pull button while a run is going', () => {
        renderPage({ busy: true });

        expect(
            screen.getByRole('button', { name: 'A run is going…' }),
        ).toBeDisabled();
    });

    it('filters the list by sync status', async () => {
        const get = vi.spyOn(router, 'get').mockImplementation(() => {});
        renderPage();

        await userEvent.click(
            screen.getByRole('button', { name: 'Changed at source (1)' }),
        );

        expect(get).toHaveBeenCalled();
        const [, query] = get.mock.calls[0] as [
            string,
            Record<string, unknown>,
        ];
        expect(query).toEqual({ status: 'changed_at_source' });
    });

    it('validates the chosen pair again, with or without reloading the mapping', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        renderPage();

        await userEvent.click(
            screen.getByRole('button', { name: 'Validate again' }),
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'Reload mapping and validate' }),
        );

        expect(post).toHaveBeenCalledTimes(2);
        const [url, data] = post.mock.calls[0] as [
            string,
            Record<string, unknown>,
        ];
        expect(url).toBe('/transaction-sync/validate');
        expect(data).toEqual({
            document_type: 'purchase-request',
            source_connection: 'default',
            target_connection: 'db2',
            refresh_mapping: false,
        });
        expect(
            (post.mock.calls[1] as [string, Record<string, unknown>])[1],
        ).toMatchObject({ refresh_mapping: true });
    });

    it('shows a validation run without a period', () => {
        renderPage({
            runs: [
                {
                    id: 3,
                    step: 'validate',
                    documentType: 'purchase-request',
                    sourceConnection: 'default',
                    targetConnection: 'db2',
                    filters: { refresh_mapping: true },
                    status: 'finished',
                    counts: { ready: 4, blocked: 1 },
                    stoppedReason: null,
                    user: 'Budi',
                    startedAt: '2026-12-07T03:00:00+00:00',
                    finishedAt: '2026-12-07T03:01:00+00:00',
                },
            ],
        });

        expect(screen.getByText('ready: 4 · blocked: 1')).toBeVisible();
        expect(screen.getByText('mapping reloaded')).toBeVisible();
    });
});
