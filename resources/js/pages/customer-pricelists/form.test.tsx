import { router } from '@inertiajs/react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import CustomerPricelistForm from '@/pages/customer-pricelists/form';
import type { CustomerPricelist } from '@/types/master-data';

afterEach(() => {
    vi.restoreAllMocks();
});

const saved: CustomerPricelist = {
    provider: 'esb',
    id: 31,
    customerId: 7,
    customerName: 'PT Serlok Mulyosari',
    productDetailId: 1051,
    productName: 'Nata de Coco',
    unit: 'PCS',
    currencyId: 1,
    currencyName: 'IDR',
    price: 12500.5,
    priceDate: '2026-11-01',
    expireDate: '2026-12-31 00:00:00',
    createdBy: 'admin',
    createdAt: '2026-10-30 09:15:00',
    editedBy: null,
    editedAt: null,
    active: null,
};

describe('Customer pricelist form', () => {
    it('starts with one empty line and lets products be added and removed', async () => {
        render(<CustomerPricelistForm pricelist={null} />);

        expect(
            screen.getByRole('heading', { name: 'New customer pricelist' }),
        ).toBeVisible();

        const lines = screen.getByRole('table', { name: 'Prices' });
        expect(within(lines).getAllByRole('row')).toHaveLength(2);
        expect(
            within(lines).getByRole('button', { name: 'Remove line 1' }),
        ).toBeDisabled();

        await userEvent.click(
            screen.getByRole('button', { name: 'Add product' }),
        );
        expect(within(lines).getAllByRole('row')).toHaveLength(3);

        await userEvent.click(
            within(lines).getByRole('button', { name: 'Remove line 2' }),
        );
        expect(within(lines).getAllByRole('row')).toHaveLength(2);
    });

    it('edits one saved price, without adding or removing products', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
        render(<CustomerPricelistForm pricelist={saved} />);

        expect(
            screen.getByRole('heading', { name: 'Edit customer price' }),
        ).toBeVisible();
        expect(
            screen.queryByRole('button', { name: 'Add product' }),
        ).not.toBeInTheDocument();
        expect(
            screen.queryByRole('button', { name: /Remove line/ }),
        ).not.toBeInTheDocument();
        expect(screen.getByLabelText('Expires')).toHaveValue('2026-12-31');

        await userEvent.clear(screen.getByLabelText('Price, line 1'));
        await userEvent.type(screen.getByLabelText('Price, line 1'), '13000');
        await userEvent.click(
            screen.getByRole('button', { name: 'Save changes' }),
        );

        const [url, options] = visit.mock.calls[0];
        expect(url).toEqual(
            expect.stringMatching(/\/customer-pricelists\/31$/),
        );
        expect(options).toMatchObject({
            method: 'put',
            data: {
                customerId: 7,
                customerName: 'PT Serlok Mulyosari',
                currencyId: 1,
                priceDate: '2026-11-01',
                expireDate: '2026-12-31',
                lines: [{ productDetailId: 1051, price: 13000 }],
            },
        });
    });
});
