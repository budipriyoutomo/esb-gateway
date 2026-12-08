import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import TransactionSyncShow from '@/pages/transaction-sync/show';

afterEach(() => {
    vi.restoreAllMocks();
});

function renderShow(
    status: string,
    canRun = true,
    lastError: string | null = null,
) {
    return render(
        <TransactionSyncShow
            document={{
                id: 7,
                documentType: 'purchase-request',
                sourceConnection: 'default',
                targetConnection: 'db2',
                sourceNumber: 'PR202603260005',
                sourceDate: '2026-03-26',
                sourceBranchName: 'Outlet Senopati',
                sourceStatusName: 'Authorized',
                status,
                targetNumber: null,
                pulledAt: '2026-12-07T03:00:00+00:00',
                payload: { number: 'PR202603260005', lines: [] },
                resolvedPayload: null,
                payloadHash: 'a'.repeat(64),
                latestSourceHash: null,
                blockReasons: [],
                lastError,
                validatedAt: null,
                sentAt: null,
            }}
            events={[]}
            canRun={canRun}
        />,
    );
}

describe('Transaction sync document', () => {
    it('settles an unconfirmed send as found on the target, with its number', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        renderShow('unconfirmed', true, 'No clear answer from db2');

        expect(screen.getByText('No clear answer from db2')).toBeVisible();

        await userEvent.type(
            screen.getByLabelText('Number in db2'),
            'PRDB20009',
        );
        await userEvent.click(
            screen.getByRole('button', { name: 'It is in db2' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        const [url, data] = post.mock.calls[0] as [
            string,
            Record<string, unknown>,
        ];
        expect(url).toBe('/transaction-sync/documents/7/mark-sent');
        expect(data).toEqual({ target_number: 'PRDB20009' });
    });

    it('settles an unconfirmed send as not on the target', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        renderShow('unconfirmed');

        await userEvent.click(
            screen.getByRole('button', { name: 'Not in db2, send again' }),
        );

        expect(post.mock.calls[0]?.[0]).toBe(
            '/transaction-sync/documents/7/mark-not-sent',
        );
    });

    it('offers no settling for other statuses or without the run permission', () => {
        const { unmount } = renderShow('synced');
        expect(
            screen.queryByRole('button', { name: 'It is in db2' }),
        ).not.toBeInTheDocument();
        unmount();

        renderShow('unconfirmed', false);
        expect(
            screen.queryByRole('button', { name: 'It is in db2' }),
        ).not.toBeInTheDocument();
    });
});
