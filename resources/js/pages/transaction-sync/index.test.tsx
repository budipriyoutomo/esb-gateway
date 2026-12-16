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
            filters={{ status: null, type: null }}
            runs={[]}
            busy={false}
            documentTypes={[
                {
                    value: 'purchase-request',
                    label: 'Purchase request',
                    filtersByBranch: true,
                },
                {
                    value: 'purchase-order',
                    label: 'Purchase order',
                    filtersByBranch: true,
                },
            ]}
            connectionNames={['default', 'db2']}
            statuses={['pulled', 'changed_at_source']}
            canRun
            environment="staging_int"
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
                filters={{ status: null, type: null }}
                runs={[]}
                busy={false}
                documentTypes={[
                    {
                        value: 'purchase-request',
                        label: 'Purchase request',
                        filtersByBranch: true,
                    },
                ]}
                connectionNames={['default', 'db2']}
                statuses={[]}
                canRun
                environment="staging_int"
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

    it('filters the list by type, keeping the status filter', async () => {
        const get = vi.spyOn(router, 'get').mockImplementation(() => {});
        const user = userEvent.setup();
        renderPage({ filters: { status: 'blocked', type: null } });

        await user.click(
            screen.getByRole('combobox', { name: 'Document type' }),
        );
        await user.click(
            screen.getByRole('option', { name: 'Purchase order' }),
        );

        const [, query] = get.mock.calls[0] as [
            string,
            Record<string, unknown>,
        ];
        expect(query).toEqual({ status: 'blocked', type: 'purchase-order' });
    });

    it('shows every type again, and keeps the type when the status changes', async () => {
        const get = vi.spyOn(router, 'get').mockImplementation(() => {});
        const user = userEvent.setup();
        renderPage({ filters: { status: null, type: 'purchase-order' } });

        expect(
            screen.getByRole('combobox', { name: 'Document type' }),
        ).toHaveTextContent('Purchase order');

        await user.click(
            screen.getByRole('button', { name: 'Changed at source (1)' }),
        );
        await user.click(
            screen.getByRole('combobox', { name: 'Document type' }),
        );
        await user.click(screen.getByRole('option', { name: 'All types' }));

        const queries = get.mock.calls.map(
            (call) => call[1] as Record<string, unknown>,
        );
        expect(queries).toEqual([
            { type: 'purchase-order', status: 'changed_at_source' },
            {},
        ]);
    });

    it('offers the type filter to whoever may only look', () => {
        renderPage({ canRun: false });

        expect(
            screen.getByRole('combobox', { name: 'Document type' }),
        ).toHaveTextContent('All types');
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

    it('sends ready documents only after a confirmation naming the target and its environment', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        renderPage({ counts: { ready: 3 } });

        await userEvent.click(
            screen.getByRole('button', { name: 'Send ready documents' }),
        );

        expect(post).not.toHaveBeenCalled();
        expect(
            screen.getByText(
                /write up to 3 purchase requests into db2 \(staging_int\)/,
            ),
        ).toBeVisible();

        await userEvent.click(
            screen.getByRole('button', { name: 'Send to db2' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        const [url, data] = post.mock.calls[0] as [
            string,
            Record<string, unknown>,
        ];
        expect(url).toBe('/transaction-sync/push');
        expect(data).toEqual({
            document_type: 'purchase-request',
            source_connection: 'default',
            target_connection: 'db2',
        });
    });

    describe('branch picker', () => {
        const branches = {
            connection: 'default',
            branches: [
                { id: 30, name: 'Outlet Bintaro', code: 'BTR' },
                { id: 31, name: 'Outlet Kemang', code: 'KMG' },
            ],
            error: null,
        };

        it('pulls every branch until branches are chosen, and reads them from the source only when asked', async () => {
            const reload = vi
                .spyOn(router, 'reload')
                .mockImplementation(() => {});
            renderPage();

            expect(screen.getByText('All branches')).toBeVisible();
            expect(reload).not.toHaveBeenCalled();

            await userEvent.click(
                screen.getByRole('button', { name: 'Choose branches' }),
            );

            expect(reload).toHaveBeenCalledTimes(1);
            expect(reload.mock.calls[0]?.[0]).toMatchObject({
                only: ['sourceBranches'],
                data: { branches_from: 'default' },
            });
        });

        it('sends the chosen branches with the pull', async () => {
            const visit = vi
                .spyOn(router, 'visit')
                .mockImplementation(() => {});
            renderPage({ sourceBranches: branches });

            await userEvent.click(
                screen.getByRole('checkbox', { name: 'Outlet Kemang (KMG)' }),
            );
            expect(screen.getByText('1 branch chosen')).toBeVisible();

            await userEvent.click(screen.getByRole('button', { name: 'Pull' }));

            const [url, options] = visit.mock.calls[0] as [
                string,
                { method: string; data: Record<string, unknown> },
            ];
            expect(url).toBe('/transaction-sync/pull');
            expect(options.method).toBe('post');
            expect(options.data).toMatchObject({
                source_connection: 'default',
                branch_ids: [31],
            });
        });

        it('narrows the list by name or code', async () => {
            renderPage({ sourceBranches: branches });

            await userEvent.type(
                screen.getByRole('searchbox', { name: 'Find a branch' }),
                'btr',
            );

            expect(
                screen.getByRole('checkbox', { name: 'Outlet Bintaro (BTR)' }),
            ).toBeVisible();
            expect(
                screen.queryByRole('checkbox', {
                    name: 'Outlet Kemang (KMG)',
                }),
            ).not.toBeInTheDocument();
        });

        it('says why the branches could not be read', () => {
            renderPage({
                sourceBranches: {
                    connection: 'default',
                    branches: [],
                    error: 'Could not read the branches of "default": The ERP service could not complete this request. (reference: abc)',
                },
            });

            expect(
                screen.getByText(/Could not read the branches of "default"/),
            ).toBeVisible();
            expect(
                screen.getByRole('button', { name: 'Try again' }),
            ).toBeVisible();
        });

        it('ignores branches read from another connection than the source', () => {
            renderPage({
                sourceBranches: { ...branches, connection: 'db2' },
            });

            expect(screen.queryAllByRole('checkbox')).toHaveLength(0);
            expect(
                screen.getByRole('button', { name: 'Choose branches' }),
            ).toBeVisible();
        });

        it('is not offered for a type whose branches are on its lines', () => {
            renderPage({
                documentTypes: [
                    {
                        value: 'memorial-journal',
                        label: 'Memorial journal',
                        filtersByBranch: false,
                    },
                ],
            });

            expect(
                screen.queryByRole('button', { name: 'Choose branches' }),
            ).not.toBeInTheDocument();
            expect(
                screen.getByText(/cannot be narrowed to branches/),
            ).toBeVisible();
        });
    });
});
