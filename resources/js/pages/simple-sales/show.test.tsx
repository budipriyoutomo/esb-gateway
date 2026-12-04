import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import SimpleSaleIndex from '@/pages/simple-sales/index';
import SimpleSaleShow from '@/pages/simple-sales/show';
import type { Permission } from '@/types';
import type { SimpleSale, SimpleSaleSummary } from '@/types/sales';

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

const everything: Permission[] = [
    'esb.invoke',
    'simple-sales.approve',
    'simple-sales.manage',
];

const sale: SimpleSale = {
    provider: 'esb',
    number: 'SPS202611010001',
    date: '2026-11-01',
    typeId: 1,
    typeName: 'Goods',
    branchId: 3,
    branchName: 'Outlet Kemang',
    locationId: 11,
    locationName: 'Gudang Jadi',
    customerId: 41,
    customerName: 'PT Sentosa Abadi',
    customerBranchId: 7,
    customerBranchName: 'Cabang Kemang',
    customerAddress: 'Jl. Kemang Raya 10',
    customerPicName: 'Rina',
    customerPicPhone: '0812000111',
    salesRepId: 5,
    salesRepName: 'Andi',
    paymentId: 2,
    paymentName: 'Credit',
    cashAccountNumber: null,
    cashAccountName: null,
    dueDays: 30,
    currencyId: 1,
    currencySign: 'Rp',
    rate: 1,
    vatInvoiceNumber: '010.000-26.00000001',
    externalNumber: 'PO-CUST-77',
    footNote: 'Terima kasih',
    notes: 'Pesanan katering',
    costTotal: 150000,
    total: 1665000,
    statusId: 1,
    statusName: 'New',
    vat: null,
    lines: [
        {
            id: 901,
            productDetailId: 2001,
            productCode: 'FG001',
            productName: 'Nasi Kotak',
            uomName: 'pcs',
            qty: 100,
            price: 15000,
            discount: 10000,
            discountPercent: 0,
            taxId: 2,
            taxName: 'PPN 11%',
            taxRate: 11,
            vatAmount: 163900,
            total: 1490000,
            luxury: false,
            notes: 'Kotak besar',
            stock: 250,
        },
    ],
    costs: [
        {
            id: 801,
            accountNumber: '6101',
            accountName: 'Biaya Kirim',
            amount: 150000,
            notes: 'Ongkir',
        },
    ],
    createdBy: 'Budi Santoso',
    createdAt: '2026-11-01 08:15:00',
    editedBy: null,
    editedAt: null,
    authorizedBy: null,
    authorizedAt: null,
};

describe('Simple sale detail', () => {
    it('shows the sale, its customer, items and costs', () => {
        render(<SimpleSaleShow sale={sale} />);

        expect(
            screen.getByRole('heading', { name: 'SPS202611010001' }),
        ).toBeVisible();
        expect(screen.getByText('PT Sentosa Abadi')).toBeVisible();
        expect(screen.getByText('Cabang Kemang')).toBeVisible();
        expect(screen.getByText('Rp 1.665.000,00')).toBeVisible();
        expect(screen.getByText(/Budi Santoso/)).toBeVisible();

        const items = screen.getByRole('table', { name: 'Items' });
        expect(within(items).getByText('Nasi Kotak')).toBeVisible();
        expect(within(items).getByText('PPN 11%')).toBeVisible();
        expect(within(items).getByText('1.490.000,00')).toBeVisible();

        const costs = screen.getByRole('table', { name: 'Additional costs' });
        expect(within(costs).getByText('Biaya Kirim')).toBeVisible();
        expect(within(costs).getByText('Ongkir')).toBeVisible();
    });

    it('names the cash account of a cash sale', () => {
        render(
            <SimpleSaleShow
                sale={{
                    ...sale,
                    paymentId: 1,
                    paymentName: 'Cash',
                    cashAccountNumber: '1101',
                    cashAccountName: 'Kas Kecil',
                }}
            />,
        );

        expect(screen.getByText('1101 · Kas Kecil')).toBeVisible();
    });

    it('offers no actions without the permissions', () => {
        granted.permissions = ['esb.invoke'];
        render(<SimpleSaleShow sale={sale} />);

        expect(screen.queryByRole('button')).not.toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'Edit' }),
        ).not.toBeInTheDocument();
    });

    it('offers edit, authorize, reject (no reason) and delete on a new sale', async () => {
        granted.permissions = everything;
        render(<SimpleSaleShow sale={sale} />);

        expect(screen.getByRole('link', { name: 'Edit' })).toHaveAttribute(
            'href',
            '/simple-sales/SPS202611010001/edit',
        );

        for (const name of ['Authorize', 'Reject', 'Delete']) {
            expect(screen.getByRole('button', { name })).toBeVisible();
        }

        // The vendor's reject takes no reason.
        await userEvent.click(screen.getByRole('button', { name: 'Reject' }));
        expect(screen.queryByLabelText(/Reason/)).not.toBeInTheDocument();
    });

    it('offers only delete once authorized: the ERP judges whether it may go', () => {
        granted.permissions = everything;
        render(
            <SimpleSaleShow
                sale={{ ...sale, statusId: 3, statusName: 'Authorized' }}
            />,
        );

        expect(
            screen.queryByRole('button', { name: 'Authorize' }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'Edit' }),
        ).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Delete' })).toBeVisible();
    });
});

const row: SimpleSaleSummary = {
    provider: 'esb',
    number: 'SPS202611010001',
    date: '2026-11-01',
    branchId: 3,
    branchName: 'Outlet Kemang',
    customerId: 41,
    customerName: 'PT Sentosa Abadi',
    paymentId: 2,
    paymentName: 'Credit',
    currencySign: 'Rp',
    total: 1665000,
    vatInvoiceNumber: null,
    statusId: 1,
    statusName: 'New',
    notes: null,
};

describe('Simple sales list', () => {
    const props = {
        sales: [row],
        pagination: null,
        filters: {},
        statuses: [
            { id: 1, name: 'New' },
            { id: 3, name: 'Authorized' },
            { id: 2, name: 'Rejected' },
        ],
        payments: [
            { id: 1, name: 'Cash' },
            { id: 2, name: 'Credit' },
        ],
    };

    it('lists the sales with a link to each', () => {
        render(<SimpleSaleIndex {...props} />);

        const table = screen.getByRole('table', { name: 'Simple sales' });
        expect(
            within(table).getByRole('link', { name: 'SPS202611010001' }),
        ).toHaveAttribute('href', '/simple-sales/SPS202611010001');
        expect(within(table).getByText('PT Sentosa Abadi')).toBeVisible();
        expect(within(table).getByText('Rp 1.665.000,00')).toBeVisible();
    });

    it('offers a new sale and an import only with the manage permission', () => {
        granted.permissions = ['esb.invoke'];
        const { unmount } = render(<SimpleSaleIndex {...props} />);

        expect(
            screen.queryByRole('link', { name: 'New simple sale' }),
        ).not.toBeInTheDocument();
        unmount();

        granted.permissions = everything;
        render(<SimpleSaleIndex {...props} />);

        expect(
            screen.getByRole('link', { name: 'New simple sale' }),
        ).toHaveAttribute('href', '/simple-sales/create');
        expect(screen.getByRole('link', { name: 'Import' })).toHaveAttribute(
            'href',
            '/imports/simple-sales',
        );
    });

    it('offers its CSV with the filters', () => {
        render(
            <SimpleSaleIndex
                {...props}
                filters={{ page: 2, customerId: 41, paymentId: 2 }}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'Export CSV' }),
        ).toHaveAttribute(
            'href',
            '/simple-sales/export?customerId=41&paymentId=2',
        );
    });

    it('filters by customer, naming the customer from the rows', () => {
        render(<SimpleSaleIndex {...props} filters={{ customerId: 41 }} />);

        expect(screen.getByLabelText('Customer')).toBeInTheDocument();
        expect(
            screen.getByRole('button', {
                name: 'Remove filter: PT Sentosa Abadi',
            }),
        ).toBeVisible();
    });
});
