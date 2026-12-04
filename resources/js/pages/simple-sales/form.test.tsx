import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import SimpleSaleForm from '@/pages/simple-sales/form';
import type { SimpleSale } from '@/types/sales';

afterEach(() => {
    vi.restoreAllMocks();
});

const options = {
    types: [
        { id: 1, name: 'Goods' },
        { id: 2, name: 'Services' },
    ],
    payments: [
        { id: 1, name: 'Cash' },
        { id: 2, name: 'Credit' },
    ],
};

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
    customerPicName: null,
    customerPicPhone: null,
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
    vatInvoiceNumber: null,
    externalNumber: 'PO-CUST-77',
    footNote: null,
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
    createdBy: null,
    createdAt: null,
    editedBy: null,
    editedAt: null,
    authorizedBy: null,
    authorizedAt: null,
};

function submitted(visit: { mock: { calls: unknown[][] } }) {
    const [url, options] = visit.mock.calls[0] as [
        string,
        { method: string; data: unknown },
    ];

    return { url, method: options.method, data: options.data };
}

describe('Simple sale form', () => {
    it('starts a new credit sale of goods with one item and no costs', () => {
        render(<SimpleSaleForm sale={null} {...options} />);

        expect(
            screen.getByRole('heading', { name: 'New simple sale' }),
        ).toBeVisible();
        expect(screen.getByLabelText('Goods')).toBeChecked();
        expect(screen.getByLabelText('Credit')).toBeChecked();
        expect(screen.getByLabelText('Rate')).toHaveValue(1);
        // A credit sale has no cash account.
        expect(screen.queryByLabelText('Cash account')).not.toBeInTheDocument();
        expect(screen.getByLabelText('Product, item 1')).toBeVisible();
        expect(
            screen.queryByLabelText('Account, cost 1'),
        ).not.toBeInTheDocument();
        // The ERP computes totals and taxes; the form shows none.
        expect(screen.queryByText(/^Total/)).not.toBeInTheDocument();
    });

    it('asks for the cash account of a cash sale, once a branch is chosen', async () => {
        render(<SimpleSaleForm sale={null} {...options} />);

        await userEvent.click(screen.getByLabelText('Cash'));

        expect(screen.getByLabelText('Cash account')).toHaveAttribute(
            'placeholder',
            'Choose a branch first',
        );
    });

    it('waits for a customer before offering its branches', () => {
        render(<SimpleSaleForm sale={null} {...options} />);

        expect(screen.getByLabelText('Customer branch')).toBeDisabled();
    });

    it('adds and removes items and costs', async () => {
        render(<SimpleSaleForm sale={null} {...options} />);

        await userEvent.click(screen.getByRole('button', { name: 'Add item' }));
        expect(screen.getByLabelText('Product, item 2')).toBeVisible();

        await userEvent.click(
            screen.getByRole('button', { name: 'Remove item 2' }),
        );
        expect(
            screen.queryByLabelText('Product, item 2'),
        ).not.toBeInTheDocument();

        await userEvent.click(screen.getByRole('button', { name: 'Add cost' }));
        expect(screen.getByLabelText('Account, cost 1')).toBeVisible();
        expect(screen.getByLabelText('Notes, cost 1')).toBeVisible();
    });

    it('sends an edited sale in the request’s names, keeping row ids', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
        render(<SimpleSaleForm sale={sale} {...options} />);

        expect(
            screen.getByRole('heading', { name: 'Edit SPS202611010001' }),
        ).toBeVisible();

        await userEvent.clear(screen.getByLabelText('Qty, item 1'));
        await userEvent.type(screen.getByLabelText('Qty, item 1'), '120');
        await userEvent.click(screen.getByLabelText('Luxury, item 1'));

        await userEvent.click(
            screen.getByRole('button', { name: 'Save changes' }),
        );

        const sent = submitted(visit);
        expect(sent.url).toMatch(/\/simple-sales\/SPS202611010001$/);
        expect(sent.method).toBe('put');
        expect(sent.data).toEqual({
            typeId: 1,
            paymentId: 2,
            date: '2026-11-01',
            branchId: 3,
            locationId: 11,
            customerId: 41,
            customerBranchId: 7,
            customerAddress: 'Jl. Kemang Raya 10',
            salesRepId: 5,
            currencyId: 1,
            rate: 1,
            dueDays: 30,
            cashAccount: null,
            vatInvoiceNumber: '',
            externalNumber: 'PO-CUST-77',
            footNote: '',
            notes: 'Pesanan katering',
            lines: [
                {
                    id: 901,
                    productDetailId: 2001,
                    qty: 120,
                    price: 15000,
                    discount: 10000,
                    discountPercent: 0,
                    taxId: 2,
                    luxury: true,
                    notes: 'Kotak besar',
                },
            ],
            costs: [
                {
                    id: 801,
                    accountNumber: '6101',
                    amount: 150000,
                    notes: 'Ongkir',
                },
            ],
        });
    });

    it('creates a new sale with a post', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
        render(<SimpleSaleForm sale={null} {...options} />);

        await userEvent.click(
            screen.getByRole('button', { name: 'Create sale' }),
        );

        const sent = submitted(visit);
        expect(sent.url).toMatch(/\/simple-sales$/);
        expect(sent.method).toBe('post');
        expect(sent.data).toMatchObject({ typeId: 1, paymentId: 2, rate: 1 });
    });
});
