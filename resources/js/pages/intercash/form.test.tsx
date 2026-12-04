import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import IntercashForm from '@/pages/intercash/form';
import type { Intercash } from '@/types/finance';

afterEach(() => {
    vi.restoreAllMocks();
});

function transfer(overrides: Partial<Intercash> = {}): Intercash {
    return {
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
        attachments: [],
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

describe('Intercash form', () => {
    it('asks for both sides of a new transfer', () => {
        render(<IntercashForm transfer={null} />);

        expect(
            screen.getByRole('heading', { name: 'New intercash transfer' }),
        ).toBeVisible();

        for (const label of [
            'From branch',
            'From account',
            'From currency',
            'From rate',
            'To branch',
            'To account',
            'To currency',
            'To rate',
            'Amount',
            'Other expenses (optional)',
            'Other expenses account',
        ]) {
            expect(screen.getByLabelText(label)).toBeInTheDocument();
        }

        expect(screen.getByLabelText('From rate')).toHaveValue(1);
        expect(screen.getByLabelText('To rate')).toHaveValue(1);
    });

    it('sends an edited transfer in the request’s names', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
        render(<IntercashForm transfer={transfer()} />);

        expect(
            screen.getByRole('heading', { name: 'Edit IC202611010001' }),
        ).toBeVisible();
        expect(screen.getByLabelText('From account')).toHaveValue(
            '1101 — Kas Kemang',
        );

        await userEvent.clear(screen.getByLabelText('Amount'));
        await userEvent.type(screen.getByLabelText('Amount'), '3000000');
        await userEvent.click(
            screen.getByRole('button', { name: 'Save changes' }),
        );

        const sent = submitted(visit);
        expect(sent.url).toMatch(/\/intercash\/IC202611010001$/);
        expect(sent.method).toBe('put');
        expect(sent.data).toEqual({
            date: '2026-11-01',
            sourceBranchId: 3,
            sourceAccount: '1101',
            sourceCurrencyId: 1,
            sourceRate: 1,
            destinationBranchId: 5,
            destinationAccount: '1102',
            destinationCurrencyId: 1,
            destinationRate: 1,
            amount: 3000000,
            otherExpenses: 10000,
            otherExpensesAccount: '6201',
            notes: 'Setor kas kecil',
        });
    });
});
