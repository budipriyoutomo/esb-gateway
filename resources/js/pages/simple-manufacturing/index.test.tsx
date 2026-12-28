import { router } from '@inertiajs/react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import SimpleManufacturingIndex from '@/pages/simple-manufacturing/index';
import type { Permission } from '@/types';
import type { SimpleManufacturingSummary } from '@/types/production';

const granted: { permissions: Permission[] } = { permissions: [] };

vi.mock('@/hooks/use-permissions', () => ({
    usePermissions: () => ({
        can: (permission: Permission) =>
            granted.permissions.includes(permission),
    }),
}));

beforeEach(() => {
    granted.permissions = [];
});

afterEach(() => {
    vi.restoreAllMocks();
});

const statuses = [
    { id: 1, name: 'New' },
    { id: 3, name: 'Authorized' },
    { id: 2, name: 'Rejected' },
];

const types = [
    { id: 1, name: 'Assembly' },
    { id: 2, name: 'Disassembly' },
];

const row: SimpleManufacturingSummary = {
    provider: 'esb',
    number: 'SM202603250001',
    date: '2026-03-25',
    bomId: 7,
    bomCode: 'BOM-07',
    bomName: 'Sambal Matah',
    typeId: 1,
    typeName: 'Assembly',
    branchId: 3,
    branchName: 'Outlet Senopati',
    qty: 10,
    statusId: 1,
    statusName: 'New',
};

describe('Simple manufacturing list', () => {
    describe('deleting', () => {
        const rows: SimpleManufacturingSummary[] = [
            row,
            {
                ...row,
                number: 'SM202603250002',
                statusId: 3,
                statusName: 'Authorized',
            },
            {
                ...row,
                number: 'SM202603250003',
                statusId: 2,
                statusName: 'Rejected',
            },
        ];

        function renderRows() {
            return render(
                <SimpleManufacturingIndex
                    entries={rows}
                    pagination={null}
                    filters={{}}
                    statuses={statuses}
                    types={types}
                />,
            );
        }

        it('offers no delete or selection without manage', () => {
            granted.permissions = [
                'esb.invoke',
                'simple-manufacturing.approve',
            ];
            renderRows();

            expect(
                screen.queryByRole('button', { name: /^Delete/ }),
            ).not.toBeInTheDocument();
            expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();
        });

        it('deletes one entry from its row after confirming', async () => {
            granted.permissions = ['esb.invoke', 'simple-manufacturing.manage'];
            const post = vi.spyOn(router, 'post').mockImplementation(() => {});
            renderRows();

            // A status the vendor does not let be deleted offers no delete.
            expect(
                screen.queryByRole('button', { name: 'Delete SM202603250003' }),
            ).not.toBeInTheDocument();

            await userEvent.click(
                screen.getByRole('button', { name: 'Delete SM202603250002' }),
            );

            const dialog = screen.getByRole('dialog');
            expect(
                within(dialog).getByText('Delete SM202603250002?'),
            ).toBeVisible();
            expect(post).not.toHaveBeenCalled();

            await userEvent.click(
                within(dialog).getByRole('button', { name: 'Delete' }),
            );

            // Through the list's own delete, so the list keeps its filters.
            expect(post).toHaveBeenCalledWith(
                '/simple-manufacturing/bulk-delete',
                { numbers: ['SM202603250002'] },
                expect.objectContaining({ preserveScroll: true }),
            );
        });

        it('deletes the picked entries together after confirming', async () => {
            granted.permissions = ['esb.invoke', 'simple-manufacturing.manage'];
            const post = vi.spyOn(router, 'post').mockImplementation(() => {});
            renderRows();

            expect(
                screen.queryByRole('button', { name: /Delete selected/ }),
            ).not.toBeInTheDocument();
            expect(
                screen.queryByRole('checkbox', {
                    name: 'Select SM202603250003',
                }),
            ).not.toBeInTheDocument();

            await userEvent.click(
                screen.getByRole('checkbox', { name: 'Select SM202603250001' }),
            );
            await userEvent.click(
                screen.getByRole('checkbox', { name: 'Select SM202603250002' }),
            );
            await userEvent.click(
                screen.getByRole('button', { name: 'Delete selected (2)' }),
            );

            const dialog = screen.getByRole('dialog');
            expect(
                within(dialog).getByText(
                    'Delete 2 simple manufacturing entries?',
                ),
            ).toBeVisible();

            await userEvent.click(
                within(dialog).getByRole('button', { name: 'Delete 2' }),
            );

            expect(post).toHaveBeenCalledWith(
                '/simple-manufacturing/bulk-delete',
                { numbers: ['SM202603250001', 'SM202603250002'] },
                expect.objectContaining({ preserveScroll: true }),
            );
        });

        it('selects every deletable row on the page at once', async () => {
            granted.permissions = ['esb.invoke', 'simple-manufacturing.manage'];
            renderRows();

            const all = screen.getByRole('checkbox', {
                name: 'Select all deletable simple manufacturing entries on this page',
            });

            await userEvent.click(all);

            expect(
                screen.getByRole('button', { name: 'Delete selected (2)' }),
            ).toBeVisible();

            await userEvent.click(all);

            expect(
                screen.queryByRole('button', { name: /Delete selected/ }),
            ).not.toBeInTheDocument();
        });
    });
});
