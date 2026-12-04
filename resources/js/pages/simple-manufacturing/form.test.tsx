import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import SimpleManufacturingForm from '@/pages/simple-manufacturing/form';
import type {
    SimpleManufacturing,
    SimpleManufacturingItem,
} from '@/types/production';

afterEach(() => {
    vi.restoreAllMocks();
});

function item(
    overrides: Partial<SimpleManufacturingItem> = {},
): SimpleManufacturingItem {
    return {
        id: 601,
        productDetailId: 2001,
        productCode: 'SL00048',
        productName: 'Tepung Sweet Mix',
        uomName: 'kg',
        formulaQty: 1,
        qty: 2.5,
        stockQty: null,
        hpp: null,
        expiredDate: '2026-12-01',
        weightFactor: null,
        actualTotalQty: null,
        ...overrides,
    };
}

const entry: SimpleManufacturing = {
    provider: 'esb',
    number: 'SM202611010001',
    date: '2026-11-01',
    notes: 'Produksi pagi',
    typeId: 1,
    typeName: 'Assembly',
    bomId: 2429,
    bomCode: 'WIP001',
    bomName: 'TEPUNG SWEET MIX',
    productCode: 'SL00048',
    productName: 'Tepung Sweet Mix',
    uomName: 'kg',
    qty: 2,
    branchId: 3,
    branchName: 'Outlet Kemang',
    originLocationId: 11,
    originLocationName: 'Gudang Bahan',
    destinationLocationId: 12,
    destinationLocationName: 'Gudang Jadi',
    statusId: 1,
    statusName: 'New',
    materials: [
        item({
            id: 501,
            productDetailId: 1051,
            productName: 'Tepung Terigu',
            qty: 3,
            expiredDate: null,
        }),
    ],
    results: [item()],
    stockUsed: false,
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

describe('Simple manufacturing form', () => {
    it('starts a new standard assembly with the configured costing', () => {
        render(
            <SimpleManufacturingForm entry={null} defaultCosting="standard" />,
        );

        expect(
            screen.getByRole('heading', { name: 'New simple manufacturing' }),
        ).toBeVisible();
        expect(screen.getByLabelText('Standard')).toBeChecked();
        expect(screen.getByLabelText('Assembly')).toBeChecked();
        expect(screen.getByLabelText('Product to make')).toBeVisible();
        // Standard costing takes the BOM's formula: no materials to enter.
        expect(
            screen.queryByRole('table', { name: 'Materials' }),
        ).not.toBeInTheDocument();
    });

    it('asks for materials and the result qty in an actual assembly', async () => {
        render(
            <SimpleManufacturingForm entry={null} defaultCosting="actual" />,
        );

        expect(screen.getByLabelText('Actual costing')).toBeChecked();
        expect(screen.getByRole('table', { name: 'Materials' })).toBeVisible();
        expect(screen.getByLabelText('Quantity made')).toBeVisible();

        await userEvent.click(
            screen.getByRole('button', { name: 'Add material' }),
        );
        expect(screen.getByLabelText('Product, material 2')).toBeVisible();
    });

    it('lists results with weight factors in an actual disassembly', async () => {
        render(
            <SimpleManufacturingForm entry={null} defaultCosting="actual" />,
        );

        await userEvent.click(screen.getByLabelText('Disassembly'));

        expect(
            screen.queryByRole('table', { name: 'Materials' }),
        ).not.toBeInTheDocument();
        expect(screen.getByRole('table', { name: 'Results' })).toBeVisible();
        expect(screen.getByLabelText('Weight factor, result 1')).toBeVisible();

        await userEvent.click(
            screen.getByRole('button', { name: 'Add result' }),
        );
        expect(screen.getByLabelText('Weight factor, result 2')).toBeVisible();
    });

    it('sends an edited actual assembly in the request’s names, keeping row ids and its type', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
        render(
            <SimpleManufacturingForm entry={entry} defaultCosting="actual" />,
        );

        expect(
            screen.getByRole('heading', { name: 'Edit SM202611010001' }),
        ).toBeVisible();
        // An entry's type cannot change.
        expect(screen.getByLabelText('Disassembly')).toBeDisabled();

        await userEvent.clear(screen.getByLabelText('Quantity'));
        await userEvent.type(screen.getByLabelText('Quantity'), '4');

        await userEvent.click(
            screen.getByRole('button', { name: 'Save changes' }),
        );

        const sent = submitted(visit);
        expect(sent.url).toMatch(/\/simple-manufacturing\/SM202611010001$/);
        expect(sent.method).toBe('put');
        expect(sent.data).toEqual({
            costing: 'actual',
            type: 1,
            branchId: 3,
            originLocationId: 11,
            destinationLocationId: 12,
            date: '2026-11-01',
            bomId: 2429,
            qty: 4,
            notes: 'Produksi pagi',
            outputs: [
                {
                    id: 601,
                    productDetailId: 2001,
                    qty: 2.5,
                    expiredDate: '2026-12-01',
                    weightFactor: null,
                },
            ],
            materials: [{ id: 501, productDetailId: 1051, qty: 3 }],
        });
    });

    it('sends no materials in the standard variant', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
        render(
            <SimpleManufacturingForm entry={entry} defaultCosting="standard" />,
        );

        await userEvent.click(
            screen.getByRole('button', { name: 'Save changes' }),
        );

        const sent = submitted(visit);
        expect(sent.data).toMatchObject({ costing: 'standard', materials: [] });
    });
});
