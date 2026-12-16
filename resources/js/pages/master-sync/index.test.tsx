import { router } from '@inertiajs/react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import type { MasterRecordSummary } from '@/lib/master-sync';
import MasterSyncIndex from '@/pages/master-sync/index';

afterEach(() => {
    vi.restoreAllMocks();
});

function summary(
    id: number,
    label: string,
    comparison: string | null,
    overrides: Partial<MasterRecordSummary> = {},
): MasterRecordSummary {
    return {
        id,
        masterType: 'supplier-category',
        sourceConnection: 'default',
        targetConnection: 'db2',
        sourceLabel: label,
        comparison,
        status: comparison === null ? 'pulled' : 'compared',
        targetId: comparison === 'different' ? 30 + id : null,
        differenceCount: comparison === 'different' ? 1 : 0,
        actions:
            comparison === 'new'
                ? ['create']
                : comparison === 'different'
                  ? ['update', 'create']
                  : [],
        comparedHash: comparison === null ? null : String(id).repeat(64),
        pulledAt: '2026-12-09T03:00:00+00:00',
        ...overrides,
    };
}

const RECORDS = [
    summary(1, 'Bahan Pokok', 'new'),
    summary(2, 'Buah', 'new'),
    summary(3, 'Sayur Segar', 'different'),
    summary(4, 'Daging', 'same'),
];

function renderIndex({
    records = RECORDS,
    canRun = true,
}: { records?: MasterRecordSummary[]; canRun?: boolean } = {}) {
    return render(
        <MasterSyncIndex
            records={{
                data: records,
                current_page: 1,
                last_page: 1,
                per_page: 50,
                total: records.length,
            }}
            counts={{
                new: 2,
                different: 1,
                same: 1,
                ambiguous: 0,
                blocked: 0,
                pending: 0,
            }}
            filters={{ type: 'supplier-category', comparison: null }}
            runs={[
                {
                    id: 9,
                    step: 'compare',
                    masterType: 'supplier-category',
                    sourceConnection: 'default',
                    targetConnection: 'db2',
                    status: 'finished',
                    counts: { new: 2, different: 1, same: 1 },
                    stoppedReason: null,
                    user: 'Budi',
                    startedAt: '2026-12-09T03:00:00+00:00',
                    finishedAt: '2026-12-09T03:01:00+00:00',
                },
            ]}
            busy={false}
            masterTypes={[
                { value: 'supplier-category', label: 'Supplier category' },
                { value: 'pricelist', label: 'Supplier price' },
            ]}
            connectionNames={['default', 'db2']}
            canRun={canRun}
            environment="staging_int"
        />,
    );
}

describe('Master sync list', () => {
    it('lists the pulled records with their comparison, filter counts and recent runs', () => {
        renderIndex();

        const table = screen.getByRole('table', {
            name: 'Pulled master records',
        });
        expect(within(table).getByText('Bahan Pokok')).toBeVisible();
        expect(within(table).getByText('Sayur Segar')).toBeVisible();
        expect(within(table).getByText('Update or Create')).toBeVisible();

        const filters = screen.getByRole('navigation', {
            name: 'Filter by comparison',
        });
        expect(within(filters).getAllByRole('button')).toHaveLength(7);

        const runs = screen.getByRole('region', { name: 'Recent runs' });
        expect(
            within(runs).getByText('new: 2 · different: 1 · same: 1'),
        ).toBeVisible();
    });

    it('switches the list to another type, even for whoever may only look', async () => {
        const get = vi.spyOn(router, 'get').mockImplementation(() => {});
        const user = userEvent.setup();
        renderIndex({ canRun: false });

        const filter = screen.getByRole('combobox', { name: 'Master type' });
        expect(filter).toHaveTextContent('Supplier category');

        await user.click(filter);
        await user.click(
            screen.getByRole('option', { name: 'Supplier price' }),
        );

        const [, query] = get.mock.calls[0] as [
            string,
            Record<string, unknown>,
        ];
        expect(query).toEqual({ type: 'pricelist' });
    });

    it('offers a tick box only on records a bulk send can take', () => {
        renderIndex();

        expect(
            screen.getByRole('checkbox', { name: 'Tick Bahan Pokok' }),
        ).toBeVisible();
        expect(
            screen.getByRole('checkbox', { name: 'Tick Sayur Segar' }),
        ).toBeVisible();
        expect(
            screen.queryByRole('checkbox', { name: 'Tick Daging' }),
        ).toBeNull();
        expect(
            screen.queryByRole('region', { name: 'Send ticked records' }),
        ).toBeNull();
    });

    it('creates the ticked new records with what the list showed, only after confirming', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        renderIndex();

        await userEvent.click(
            screen.getByRole('checkbox', { name: 'Tick Bahan Pokok' }),
        );
        await userEvent.click(
            screen.getByRole('checkbox', { name: 'Tick Buah' }),
        );
        await userEvent.click(
            screen.getByRole('checkbox', { name: 'Tick Sayur Segar' }),
        );

        const bar = screen.getByRole('region', {
            name: 'Send ticked records',
        });
        await userEvent.click(
            within(bar).getByRole('button', { name: 'Create 2 in db2' }),
        );
        expect(post).not.toHaveBeenCalled();

        const dialog = screen.getByRole('dialog');
        expect(within(dialog).getByText('Bahan Pokok')).toBeVisible();
        expect(within(dialog).getByText('Buah')).toBeVisible();
        expect(within(dialog).queryByText('Sayur Segar')).toBeNull();
        expect(
            within(dialog).getByText(/staging_int/, { selector: 'h2' }),
        ).toBeVisible();

        await userEvent.click(
            within(dialog).getByRole('button', { name: 'Yes, create 2' }),
        );

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toBe('/master-sync/send-many');
        expect(post.mock.calls[0]?.[1]).toEqual({
            master_type: 'supplier-category',
            source_connection: 'default',
            target_connection: 'db2',
            action: 'create',
            records: [
                { id: 1, compared_hash: '1'.repeat(64) },
                { id: 2, compared_hash: '2'.repeat(64) },
            ],
        });
    });

    it('updates the ticked records that differ', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        renderIndex();

        await userEvent.click(
            screen.getByRole('checkbox', { name: 'Tick Sayur Segar' }),
        );
        const bar = screen.getByRole('region', {
            name: 'Send ticked records',
        });
        expect(
            within(bar).queryByRole('button', { name: /^Create/ }),
        ).toBeNull();

        await userEvent.click(
            within(bar).getByRole('button', { name: 'Update 1 in db2' }),
        );
        await userEvent.click(
            within(screen.getByRole('dialog')).getByRole('button', {
                name: 'Yes, update 1',
            }),
        );

        expect(post.mock.calls[0]?.[1]).toMatchObject({
            action: 'update',
            records: [{ id: 3, compared_hash: '3'.repeat(64) }],
        });
    });

    it('sends records of one connection pair at a time', async () => {
        renderIndex({
            records: [
                summary(1, 'Bahan Pokok', 'new'),
                summary(2, 'Buah', 'new', { targetConnection: 'db3' }),
            ],
        });

        await userEvent.click(
            screen.getByRole('checkbox', { name: 'Tick Bahan Pokok' }),
        );
        await userEvent.click(
            screen.getByRole('checkbox', { name: 'Tick Buah' }),
        );

        const bar = screen.getByRole('region', {
            name: 'Send ticked records',
        });
        expect(
            within(bar).getByText(
                'Tick records of one connection pair at a time.',
            ),
        ).toBeVisible();
        expect(
            within(bar).queryByRole('button', { name: /^Create/ }),
        ).toBeNull();
    });

    it('offers no tick boxes to someone who may not run a sync', () => {
        renderIndex({ canRun: false });

        expect(screen.queryAllByRole('checkbox')).toHaveLength(0);
    });
});
