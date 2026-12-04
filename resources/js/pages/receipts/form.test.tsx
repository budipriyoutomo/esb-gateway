import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import ReceiptForm from '@/pages/receipts/form';
import type { Receipt } from '@/types/finance';

afterEach(() => {
    vi.restoreAllMocks();
});

function receipt(overrides: Partial<Receipt> = {}): Receipt {
    return {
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
        total: 1000000,
        statusId: 1,
        statusName: 'New',
        attachments: [],
        lines: [
            {
                branchId: 5,
                accountNumber: '7101',
                accountName: 'Pendapatan Lain-lain',
                description: 'Minyak bekas',
                amount: 1000000,
            },
        ],
        createdBy: null,
        createdAt: null,
        editedBy: null,
        editedAt: null,
        authorizedBy: null,
        authorizedAt: null,
        ...overrides,
    };
}

function submitted(visit: { mock: { calls: unknown[][] } }) {
    const [url, options] = visit.mock.calls[0] as [
        string,
        { method: string; data: unknown },
    ];

    return { url, method: options.method, data: options.data };
}

describe('Receipt form', () => {
    it('starts as cash, asking for the cash / bank account', () => {
        render(
            <ReceiptForm receipt={null} cashOnly={false} branchNames={{}} />,
        );

        expect(
            screen.getByRole('heading', { name: 'New receipt' }),
        ).toBeVisible();
        expect(screen.getByLabelText('Payment')).toHaveValue('1');
        expect(screen.getByLabelText('Cash / bank account')).toBeVisible();
        expect(
            screen.queryByLabelText('Credit term, days'),
        ).not.toBeInTheDocument();
    });

    it('switching to credit asks for the customer, credit term and reference', async () => {
        render(
            <ReceiptForm receipt={null} cashOnly={false} branchNames={{}} />,
        );

        await userEvent.selectOptions(screen.getByLabelText('Payment'), '2');

        expect(screen.getByLabelText('Customer')).toBeVisible();
        expect(screen.getByLabelText('Credit term, days')).toBeVisible();
        expect(screen.getByLabelText('Reference (optional)')).toBeVisible();
        expect(
            screen.queryByLabelText('Cash / bank account'),
        ).not.toBeInTheDocument();
    });

    it('is a cash receipt with no payment choice from Cash received', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
        render(<ReceiptForm receipt={null} cashOnly branchNames={{}} />);

        expect(
            screen.getByRole('heading', { name: 'New cash receipt' }),
        ).toBeVisible();
        expect(screen.queryByLabelText('Payment')).not.toBeInTheDocument();
        expect(screen.getByLabelText('Cash / bank account')).toBeVisible();
        expect(
            screen.getByLabelText('Customer (optional)'),
        ).toBeInTheDocument();

        await userEvent.type(screen.getByLabelText('Date'), '2026-11-01');
        await userEvent.click(
            screen.getByRole('button', { name: 'Create receipt' }),
        );

        const sent = submitted(visit);
        expect(sent.url).toMatch(/\/receipts$/);
        expect(sent.method).toBe('post');
        expect(sent.data).toMatchObject({ paymentId: 1 });
    });

    it('sends an edited credit receipt in the request’s names', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
        render(
            <ReceiptForm
                receipt={receipt()}
                cashOnly={false}
                branchNames={{ 3: 'Outlet Kemang', 5: 'Outlet Senopati' }}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'Edit RC202611010001' }),
        ).toBeVisible();

        await userEvent.clear(screen.getByLabelText('Amount, line 1'));
        await userEvent.type(screen.getByLabelText('Amount, line 1'), '1500');
        await userEvent.click(
            screen.getByRole('button', { name: 'Save changes' }),
        );

        const sent = submitted(visit);
        expect(sent.url).toMatch(/\/receipts\/RC202611010001$/);
        expect(sent.method).toBe('put');
        expect(sent.data).toEqual({
            date: '2026-11-01',
            branchId: 3,
            paymentId: 2,
            currencyId: 1,
            rate: 1,
            cashAccount: null,
            customerId: 41,
            creditTermDays: 30,
            reference: 'INV-CUST-77',
            notes: 'Jual minyak goreng bekas',
            lines: [
                {
                    branchId: 5,
                    coaNo: '7101',
                    description: 'Minyak bekas',
                    amount: 1500,
                },
            ],
        });
    });

    it('names the branches of an edited receipt', () => {
        render(
            <ReceiptForm
                receipt={receipt()}
                cashOnly={false}
                branchNames={{ 3: 'Outlet Kemang', 5: 'Outlet Senopati' }}
            />,
        );

        expect(screen.getByLabelText('Branch')).toHaveValue('Outlet Kemang');
        expect(screen.getByLabelText('Branch, line 1')).toHaveValue(
            'Outlet Senopati',
        );
    });
});
