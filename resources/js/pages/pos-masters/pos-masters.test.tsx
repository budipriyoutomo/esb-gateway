import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import PosMenuForm from '@/pages/pos-masters/form';
import PosMastersIndex from '@/pages/pos-masters/index';
import PosPaymentForm from '@/pages/pos-masters/payment-form';
import PosPaymentNames from '@/pages/pos-masters/payment-names';
import PosMasterPayments from '@/pages/pos-masters/payments';
import type { PosMenuRow } from '@/types/pos-master';

vi.mock('@/hooks/use-permissions', () => ({
    usePermissions: () => ({ can: () => true }),
}));

afterEach(() => {
    vi.restoreAllMocks();
});

const rows: PosMenuRow[] = [
    {
        source: 'closing',
        key: 'abc',
        code: 'SU-001',
        name: 'Salmon Roll',
        recaps: 2,
        state: 'new',
        menus: [],
    },
    {
        source: 'pos_only',
        key: 'OCHA',
        code: 'OCHA',
        name: 'Ocha',
        recaps: 1,
        state: 'in-esb',
        menus: [{ id: 190, code: 'OCHA', name: 'Ocha Dingin' }],
    },
];

function renderIndex(canAdd: boolean) {
    render(
        <PosMastersIndex
            canAdd={canAdd}
            filters={{}}
            counts={{ new: 1, 'in-esb': 1, ambiguous: 0, mapped: 0 }}
            listInfo={{ menusRead: 5, readAt: '2026-12-30T01:00:00Z' }}
            items={{
                data: rows,
                current_page: 1,
                last_page: 1,
                per_page: 50,
                total: 2,
            }}
        />,
    );
}

describe('POS masters list', () => {
    it('offers "Add to ESB" only for an item the ESB lacks', () => {
        renderIndex(true);

        expect(
            screen
                .getByRole('link', { name: 'Add Salmon Roll to ESB' })
                .getAttribute('href'),
        ).toContain('/pos-masters/closing/abc/add');
        expect(
            screen.queryByRole('link', { name: 'Add Ocha to ESB' }),
        ).toBeNull();
        expect(screen.getByRole('link', { name: 'Map Ocha' })).toBeTruthy();
    });

    it('offers nothing to someone who may not add', () => {
        renderIndex(false);

        expect(
            screen.queryByRole('link', { name: 'Add Salmon Roll to ESB' }),
        ).toBeNull();
    });
});

describe('Add POS menu form', () => {
    it.each(['closing', 'pos_only'] as const)(
        'offers a bill of material for a %s item',
        (source) => {
            render(
                <PosMenuForm
                    item={{
                        source,
                        key: '110809',
                        code: '110809',
                        name: 'Ocha',
                        prices: [],
                    }}
                    categories={[]}
                    templates={[]}
                />,
            );

            expect(
                screen.getByLabelText('Bill of material (optional)'),
            ).toBeTruthy();
        },
    );

    it('takes the accounts from the category and sends only priced templates', async () => {
        const user = userEvent.setup();
        const post = vi
            .spyOn(router, 'post')
            .mockImplementation(() => undefined);

        render(
            <PosMenuForm
                item={{
                    source: 'closing',
                    key: 'abc',
                    code: 'SU-001',
                    name: 'Salmon Roll',
                    prices: [15000],
                }}
                categories={[
                    {
                        detailId: 34,
                        label: 'Food › Main',
                        salesAccount: 'Sales - Food',
                        cogsAccount: 'COGS - Food',
                        discountAccount: 'Food Discount',
                    },
                ]}
                templates={[
                    { id: 18, name: 'Dine in' },
                    { id: 19, name: 'Delivery' },
                ]}
            />,
        );

        await user.selectOptions(screen.getByLabelText('Menu category'), '34');
        await user.selectOptions(screen.getByLabelText('Tax'), '2');
        await user.selectOptions(
            screen.getByLabelText('Other tax (service charge)'),
            '1',
        );
        await user.type(screen.getByLabelText('Delivery'), '17000');
        await user.click(screen.getByRole('button', { name: 'Add to ESB' }));

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0]?.[0]).toContain('/pos-masters/closing/abc');
        expect(post.mock.calls[0]?.[1]).toMatchObject({
            code: 'SU-001',
            name: 'Salmon Roll',
            categoryDetailId: '34',
            salesAccount: 'Sales - Food',
            cogsAccount: 'COGS - Food',
            discountAccount: 'Food Discount',
            tax: '2',
            otherTax: '1',
            templates: [{ id: 19, price: 17000 }],
        });
    });
});

describe('POS payment methods', () => {
    it('offers an account only to a method that lacks one', () => {
        render(
            <PosMasterPayments
                canAdd
                filters={{}}
                counts={{ new: 1, unnamed: 0, mapped: 1 }}
                payments={[
                    {
                        paymentMethod: 'Debit/BCA',
                        recaps: 3,
                        esbName: null,
                        state: 'new',
                        missingOutlets: ['STTSM'],
                        accounts: [],
                    },
                    {
                        paymentMethod: 'Cash',
                        recaps: 5,
                        esbName: 'CASH',
                        state: 'mapped',
                        missingOutlets: [],
                        accounts: [
                            {
                                paymentMethod: 'Cash',
                                outletCode: null,
                                coaNo: '1 1 01',
                                coaName: 'Kas',
                                merchantDiscountRate: '0',
                            },
                        ],
                    },
                ]}
            />,
        );

        expect(
            screen
                .getByRole('link', { name: 'Add account for Debit/BCA' })
                .getAttribute('href'),
        ).toBe('/pos-masters/payment-methods/add/Debit%2FBCA');
        expect(
            screen.queryByRole('link', { name: 'Add account for Cash' }),
        ).toBeNull();
    });

    it('sends the account for one outlet once the default exists', async () => {
        const user = userEvent.setup();
        const post = vi
            .spyOn(router, 'post')
            .mockImplementation(() => undefined);

        render(
            <PosPaymentForm
                payment={{
                    paymentMethod: 'Cash',
                    recaps: 1,
                    esbName: 'CASH',
                    state: 'new',
                    missingOutlets: [],
                    accounts: [],
                }}
                hasDefault
                outlets={[{ code: 'STTSM', name: 'Tunjungan' }]}
            />,
        );

        expect(
            screen.queryByRole('option', { name: 'All outlets (default)' }),
        ).toBeNull();
        await user.selectOptions(screen.getByLabelText('Outlet'), 'STTSM');
        await user.type(
            screen.getByLabelText('Merchant discount rate (%)'),
            '0.7',
        );
        await user.click(screen.getByRole('button', { name: 'Add account' }));

        expect(post.mock.calls[0]?.[0]).toContain(
            '/pos-masters/payment-methods/Cash',
        );
        expect(post.mock.calls[0]?.[1]).toMatchObject({
            esbName: 'CASH',
            outletCode: 'STTSM',
            merchantDiscountRate: '0.7',
        });
    });
});

describe('ESB payment method names', () => {
    it('sends every name together', async () => {
        const user = userEvent.setup();
        const put = vi.spyOn(router, 'put').mockImplementation(() => undefined);

        render(
            <PosPaymentNames
                names={[
                    { paymentMethod: 'Cash', esbName: null, recaps: 2 },
                    { paymentMethod: 'QRIS', esbName: 'QRIS', recaps: 1 },
                ]}
            />,
        );

        await user.type(screen.getByLabelText('ESB name of Cash'), 'CASH');
        await user.click(screen.getByRole('button', { name: 'Save names' }));

        expect(put.mock.calls[0]?.[1]).toEqual({
            names: [
                { paymentMethod: 'Cash', esbName: 'CASH' },
                { paymentMethod: 'QRIS', esbName: 'QRIS' },
            ],
        });
    });
});
