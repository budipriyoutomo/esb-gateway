import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import PosMenuForm from '@/pages/pos-masters/form';
import PosMastersIndex from '@/pages/pos-masters/index';
import type { PosMenuRow } from '@/types/pos-master';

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
