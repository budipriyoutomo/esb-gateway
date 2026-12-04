import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import IntercashIndex from '@/pages/intercash/index';
import IntercashShow from '@/pages/intercash/show';
import type { Permission } from '@/types';
import type { Intercash, IntercashSummary } from '@/types/finance';

const granted: { permissions: Permission[] } = { permissions: [] };

vi.mock('@/hooks/use-permissions', () => ({
    usePermissions: () => ({
        can: (permission: Permission) =>
            granted.permissions.includes(permission),
    }),
}));

beforeEach(() => {
    granted.permissions = ['esb.invoke'];
});

const row: IntercashSummary = {
    provider: 'esb',
    number: 'IC202611010001',
    date: '2026-11-01',
    sourceBranchId: 3,
    sourceBranchName: 'Outlet Kemang',
    sourceAccountNumber: '1101',
    destinationBranchId: 5,
    destinationBranchName: 'Outlet Senopati',
    destinationAccountNumber: '1102',
    sourceTotal: 2500000,
    statusId: 1,
    statusName: 'New',
    notes: 'Setor kas kecil',
};

const transfer: Intercash = {
    ...row,
    amount: 2500000,
    sourceAccountName: 'Kas Kemang',
    sourceCurrencyId: 1,
    sourceCurrencySign: 'Rp',
    sourceRate: 1,
    destinationAccountName: 'Bank BCA Senopati',
    destinationCurrencyId: 1,
    destinationCurrencySign: 'Rp',
    destinationRate: 1,
    destinationTotal: 2490000,
    otherExpenses: 10000,
    otherExpensesAccountNumber: '6201',
    otherExpensesAccountName: 'Biaya Administrasi Bank',
    attachments: ['https://files.esb.co.id/intercash/ic-1.jpg'],
    createdBy: 'Budi Santoso',
    createdAt: '2026-11-01 08:15:00',
    editedBy: null,
    editedAt: null,
    authorizedBy: null,
    authorizedAt: null,
};

describe('Intercash detail', () => {
    it('shows where the money left and where it arrived', () => {
        render(<IntercashShow transfer={transfer} />);

        expect(
            screen.getByRole('heading', { name: 'IC202611010001' }),
        ).toBeVisible();

        const from = screen.getByRole('region', { name: 'From' });
        expect(within(from).getByText('Outlet Kemang')).toBeVisible();
        expect(within(from).getByText('1101 · Kas Kemang')).toBeVisible();
        expect(within(from).getByText('Rp 2.500.000,00')).toBeVisible();

        const to = screen.getByRole('region', { name: 'To' });
        expect(within(to).getByText('Outlet Senopati')).toBeVisible();
        expect(within(to).getByText('1102 · Bank BCA Senopati')).toBeVisible();
        expect(within(to).getByText('Rp 2.490.000,00')).toBeVisible();
    });

    it('shows the other expenses with their account', () => {
        render(<IntercashShow transfer={transfer} />);

        expect(
            screen.getByText('6201 · Biaya Administrasi Bank'),
        ).toBeVisible();
        expect(screen.getByText('Rp 10.000,00')).toBeVisible();
        expect(screen.getByText(/Budi Santoso/)).toBeVisible();
    });

    it('leaves out other expenses that are not there', () => {
        render(
            <IntercashShow
                transfer={{
                    ...transfer,
                    otherExpenses: 0,
                    otherExpensesAccountNumber: null,
                    otherExpensesAccountName: null,
                }}
            />,
        );

        expect(screen.queryByText('Other expenses')).not.toBeInTheDocument();
    });

    it('links the attachments and offers no actions without the permissions', () => {
        render(<IntercashShow transfer={transfer} />);

        expect(
            screen.getByRole('link', { name: 'Attachment 1' }),
        ).toHaveAttribute('href', 'https://files.esb.co.id/intercash/ic-1.jpg');
        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('offers authorize, reject (no reason) and delete on a new transfer', async () => {
        granted.permissions = [
            'esb.invoke',
            'intercash.approve',
            'intercash.manage',
        ];
        render(<IntercashShow transfer={transfer} />);

        for (const name of ['Authorize', 'Reject', 'Delete']) {
            expect(screen.getByRole('button', { name })).toBeVisible();
        }

        // The vendor's reject takes no reason.
        await userEvent.click(screen.getByRole('button', { name: 'Reject' }));
        expect(screen.queryByLabelText(/Reason/)).not.toBeInTheDocument();
    });

    it('offers only delete once authorized', () => {
        granted.permissions = [
            'esb.invoke',
            'intercash.approve',
            'intercash.manage',
        ];
        render(
            <IntercashShow
                transfer={{
                    ...transfer,
                    statusId: 3,
                    statusName: 'Authorized',
                }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Authorize' }),
        ).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Delete' })).toBeVisible();
    });

    it('offers edit on a new transfer with the manage permission', () => {
        granted.permissions = ['esb.invoke', 'intercash.manage'];
        const { unmount } = render(<IntercashShow transfer={transfer} />);

        expect(screen.getByRole('link', { name: 'Edit' })).toHaveAttribute(
            'href',
            '/intercash/IC202611010001/edit',
        );
        unmount();

        render(
            <IntercashShow
                transfer={{
                    ...transfer,
                    statusId: 3,
                    statusName: 'Authorized',
                }}
            />,
        );
        expect(
            screen.queryByRole('link', { name: 'Edit' }),
        ).not.toBeInTheDocument();
    });

    it('offers to remove every attachment, and to attach once there are none', () => {
        granted.permissions = ['esb.invoke', 'intercash.manage'];
        const { unmount } = render(<IntercashShow transfer={transfer} />);

        expect(
            screen.getByRole('button', { name: 'Remove all' }),
        ).toBeVisible();
        expect(
            screen.queryByLabelText('Files to attach'),
        ).not.toBeInTheDocument();
        unmount();

        render(<IntercashShow transfer={{ ...transfer, attachments: [] }} />);
        expect(screen.getByLabelText('Files to attach')).toBeInTheDocument();
    });
});

describe('Intercash list', () => {
    const props = {
        transfers: [row],
        pagination: null,
        filters: {},
        statuses: [
            { id: 1, name: 'New' },
            { id: 3, name: 'Authorized' },
        ],
    };

    it('offers a new transfer with the manage permission', () => {
        const { unmount } = render(<IntercashIndex {...props} />);
        expect(
            screen.queryByRole('link', { name: 'New transfer' }),
        ).not.toBeInTheDocument();
        unmount();

        granted.permissions = ['esb.invoke', 'intercash.manage'];
        render(<IntercashIndex {...props} />);
        expect(
            screen.getByRole('link', { name: 'New transfer' }),
        ).toHaveAttribute('href', '/intercash/create');
    });

    it('lists the transfers with both sides and a link to each', () => {
        render(<IntercashIndex {...props} />);

        const table = screen.getByRole('table', { name: 'Intercash' });
        expect(
            within(table).getByRole('link', { name: 'IC202611010001' }),
        ).toHaveAttribute('href', '/intercash/IC202611010001');
        expect(within(table).getByText('Outlet Kemang')).toBeVisible();
        expect(within(table).getByText('Outlet Senopati')).toBeVisible();
        expect(within(table).getByText('2.500.000,00')).toBeVisible();
    });

    it('names branch filters from the rows and exports with the filters', () => {
        render(
            <IntercashIndex
                {...props}
                filters={{ page: 2, sourceBranchId: 3, destinationBranchId: 5 }}
            />,
        );

        expect(
            screen.getByRole('button', {
                name: 'Remove filter: From Outlet Kemang',
            }),
        ).toBeVisible();
        expect(
            screen.getByRole('button', {
                name: 'Remove filter: To Outlet Senopati',
            }),
        ).toBeVisible();
        expect(
            screen.getByRole('link', { name: 'Export CSV' }),
        ).toHaveAttribute(
            'href',
            '/intercash/export?sourceBranchId=3&destinationBranchId=5',
        );
    });
});
