import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import ReceiptIndex from '@/pages/receipts/index';
import ReceiptShow from '@/pages/receipts/show';
import type { Permission } from '@/types';
import type { Receipt, ReceiptSummary } from '@/types/finance';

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

const receipt: Receipt = {
    provider: 'esb',
    number: 'RC202611010001',
    date: '2026-11-01',
    dueDate: '2026-12-01',
    branchId: 3,
    customerId: 41,
    customerName: 'PT Sentosa Abadi',
    paymentId: 2,
    paymentName: 'Credit',
    creditTermDays: 30,
    currencyId: 1,
    currencyName: 'Rupiah',
    currencySign: 'Rp',
    rate: 1,
    cashAccountNumber: null,
    cashAccountName: null,
    reference: 'INV-CUST-77',
    notes: 'Jual minyak goreng bekas',
    total: 1390000,
    statusId: 1,
    statusName: 'New',
    attachments: ['https://files.esb.co.id/receipt/rc-1.pdf'],
    lines: [
        {
            branchId: 3,
            accountNumber: '7101',
            accountName: 'Pendapatan Lain-lain',
            description: 'Minyak bekas 100 liter',
            amount: 1000000,
        },
        {
            branchId: 5,
            accountNumber: '7102',
            accountName: 'Pendapatan Sewa',
            description: 'Sewa rak',
            amount: 390000,
        },
    ],
    createdBy: 'budi',
    createdAt: '2026-11-01 08:15:00',
    editedBy: null,
    editedAt: null,
    authorizedBy: null,
    authorizedAt: null,
};

describe('Receipt detail', () => {
    it('shows the receipt, its customer, credit terms and lines with branch names', () => {
        render(
            <ReceiptShow
                receipt={receipt}
                branchNames={{ 3: 'Outlet Kemang', 5: 'Outlet Senopati' }}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'RC202611010001' }),
        ).toBeVisible();
        expect(screen.getByText('PT Sentosa Abadi')).toBeVisible();
        expect(screen.getByText('Rp 1.390.000,00')).toBeVisible();
        expect(screen.getByText('30 days')).toBeVisible();
        expect(screen.getByText('INV-CUST-77')).toBeVisible();
        expect(screen.getByText(/budi/)).toBeVisible();

        const lines = screen.getByRole('table', { name: 'Lines' });
        expect(within(lines).getByText('Outlet Senopati')).toBeVisible();
        expect(within(lines).getByText('Pendapatan Sewa')).toBeVisible();
        expect(within(lines).getByText('Sewa rak')).toBeVisible();
        expect(within(lines).getByText('390.000,00')).toBeVisible();
    });

    it('names a branch it cannot resolve by its id', () => {
        render(
            <ReceiptShow
                receipt={receipt}
                branchNames={{ 3: 'Outlet Kemang' }}
            />,
        );

        const lines = screen.getByRole('table', { name: 'Lines' });
        expect(within(lines).getByText('Branch #5')).toBeVisible();
    });

    it('names the cash account of a cash receipt and shows no credit term', () => {
        render(
            <ReceiptShow
                receipt={{
                    ...receipt,
                    paymentId: 1,
                    paymentName: 'Cash',
                    cashAccountNumber: '1101',
                    cashAccountName: 'Kas Kemang',
                    creditTermDays: null,
                    reference: null,
                }}
                branchNames={{}}
            />,
        );

        expect(screen.getByText('1101 · Kas Kemang')).toBeVisible();
        expect(screen.queryByText('Credit term')).not.toBeInTheDocument();
    });

    it('links the attachments', () => {
        render(<ReceiptShow receipt={receipt} branchNames={{}} />);

        expect(
            screen.getByRole('link', { name: 'Attachment 1' }),
        ).toHaveAttribute('href', 'https://files.esb.co.id/receipt/rc-1.pdf');
    });

    it('offers no actions without the permissions', () => {
        render(<ReceiptShow receipt={receipt} branchNames={{}} />);

        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });

    it('offers authorize, reject with an optional reason and delete on a new receipt', async () => {
        granted.permissions = [
            'esb.invoke',
            'receipts.approve',
            'receipts.manage',
        ];
        render(<ReceiptShow receipt={receipt} branchNames={{}} />);

        for (const name of ['Authorize', 'Reject', 'Delete']) {
            expect(screen.getByRole('button', { name })).toBeVisible();
        }

        await userEvent.click(screen.getByRole('button', { name: 'Reject' }));
        expect(screen.getByLabelText('Reason (optional)')).toBeVisible();
    });

    it('offers decisions while waiting for approval too', () => {
        granted.permissions = ['esb.invoke', 'receipts.approve'];
        render(
            <ReceiptShow
                receipt={{
                    ...receipt,
                    statusId: 38,
                    statusName: 'Waiting For Approval',
                }}
                branchNames={{}}
            />,
        );

        expect(screen.getByRole('button', { name: 'Authorize' })).toBeVisible();
        expect(
            screen.queryByRole('button', { name: 'Delete' }),
        ).not.toBeInTheDocument();
    });

    it('offers only delete once authorized: the ERP judges whether it may go', () => {
        granted.permissions = [
            'esb.invoke',
            'receipts.approve',
            'receipts.manage',
        ];
        render(
            <ReceiptShow
                receipt={{ ...receipt, statusId: 3, statusName: 'Authorized' }}
                branchNames={{}}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Authorize' }),
        ).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Delete' })).toBeVisible();
    });

    it('offers edit on a new receipt with the manage permission', () => {
        granted.permissions = ['esb.invoke', 'receipts.manage'];
        const { unmount } = render(
            <ReceiptShow receipt={receipt} branchNames={{}} />,
        );

        expect(screen.getByRole('link', { name: 'Edit' })).toHaveAttribute(
            'href',
            '/receipts/RC202611010001/edit',
        );
        unmount();

        render(
            <ReceiptShow
                receipt={{ ...receipt, statusId: 3, statusName: 'Authorized' }}
                branchNames={{}}
            />,
        );
        expect(
            screen.queryByRole('link', { name: 'Edit' }),
        ).not.toBeInTheDocument();
    });

    it('offers to attach files only while the receipt has none', () => {
        granted.permissions = ['esb.invoke', 'receipts.manage'];
        const { unmount } = render(
            <ReceiptShow
                receipt={{ ...receipt, attachments: [] }}
                branchNames={{}}
            />,
        );

        expect(screen.getByLabelText('Files to attach')).toBeInTheDocument();
        unmount();

        render(<ReceiptShow receipt={receipt} branchNames={{}} />);
        expect(
            screen.queryByLabelText('Files to attach'),
        ).not.toBeInTheDocument();
        expect(
            screen.getByText(/would replace the current attachments/),
        ).toBeVisible();
        expect(
            screen.queryByRole('button', { name: 'Remove all' }),
        ).not.toBeInTheDocument();
    });
});

const row: ReceiptSummary = {
    provider: 'esb',
    number: 'RC202611010001',
    date: '2026-11-01',
    branchName: 'Outlet Kemang',
    customerName: 'PT Sentosa Abadi',
    paymentName: 'Credit',
    total: 1390000,
    statusId: 1,
    statusName: 'New',
    notes: null,
};

describe('Receipts list', () => {
    const props = {
        receipts: [row],
        pagination: null,
        filters: {},
        statuses: [
            { id: 1, name: 'New' },
            { id: 38, name: 'Waiting For Approval' },
        ],
        payments: [
            { id: 1, name: 'Cash' },
            { id: 2, name: 'Credit' },
        ],
        cashOnly: false,
    };

    it('lists the receipts with a link to each', () => {
        render(<ReceiptIndex {...props} />);

        expect(screen.getByRole('heading', { name: 'Receipts' })).toBeVisible();

        const table = screen.getByRole('table', { name: 'Receipts' });
        expect(
            within(table).getByRole('link', { name: 'RC202611010001' }),
        ).toHaveAttribute('href', '/receipts/RC202611010001');
        expect(within(table).getByText('PT Sentosa Abadi')).toBeVisible();
        expect(within(table).getByText('Credit')).toBeVisible();
        expect(within(table).getByText('1.390.000,00')).toBeVisible();
    });

    it('filters by payment and exports with the filters', () => {
        render(<ReceiptIndex {...props} filters={{ page: 2, paymentId: 2 }} />);

        expect(screen.getByLabelText('Payment')).toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Export CSV' }),
        ).toHaveAttribute('href', '/receipts/export?paymentId=2');
    });

    it('names a branch filter from the rows, which all share it', () => {
        render(<ReceiptIndex {...props} filters={{ branchId: 3 }} />);

        expect(
            screen.getByRole('button', {
                name: 'Remove filter: Outlet Kemang',
            }),
        ).toBeVisible();
    });

    it('offers a new receipt, or a new cash receipt, with the manage permission', () => {
        const { unmount } = render(<ReceiptIndex {...props} />);
        expect(
            screen.queryByRole('link', { name: 'New receipt' }),
        ).not.toBeInTheDocument();
        unmount();

        granted.permissions = ['esb.invoke', 'receipts.manage'];
        const second = render(<ReceiptIndex {...props} />);
        expect(
            screen.getByRole('link', { name: 'New receipt' }),
        ).toHaveAttribute('href', '/receipts/create');
        second.unmount();

        render(<ReceiptIndex {...props} cashOnly />);
        expect(
            screen.getByRole('link', { name: 'New cash receipt' }),
        ).toHaveAttribute('href', '/cash-received/create');
    });

    it('offers the Excel import from Receipts with the manage permission', () => {
        granted.permissions = ['esb.invoke', 'receipts.manage'];
        render(<ReceiptIndex {...props} />);

        expect(screen.getByRole('link', { name: 'Import' })).toHaveAttribute(
            'href',
            '/imports/receipts',
        );
    });

    it('is Cash received when locked to cash: no payment filter or column', () => {
        render(
            <ReceiptIndex
                {...props}
                cashOnly
                receipts={[{ ...row, paymentName: 'Cash' }]}
                filters={{ branchId: 3 }}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'Cash received' }),
        ).toBeVisible();
        expect(screen.queryByLabelText('Payment')).not.toBeInTheDocument();

        const table = screen.getByRole('table', { name: 'Cash received' });
        expect(
            within(table).queryByRole('columnheader', { name: 'Payment' }),
        ).not.toBeInTheDocument();
        expect(
            screen.getByRole('link', { name: 'Export CSV' }),
        ).toHaveAttribute('href', '/cash-received/export?branchId=3');
    });
});
