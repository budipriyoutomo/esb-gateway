import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import SimpleManufacturingIndex from '@/pages/simple-manufacturing/index';
import SimpleManufacturingShow from '@/pages/simple-manufacturing/show';
import type { Permission } from '@/types';
import type {
    SimpleManufacturing,
    SimpleManufacturingSummary,
} from '@/types/production';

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
    'simple-manufacturing.approve',
    'simple-manufacturing.manage',
];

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
    qty: 2.5,
    branchId: 3,
    branchName: 'Outlet Kemang',
    originLocationId: 11,
    originLocationName: 'Gudang Bahan',
    destinationLocationId: 12,
    destinationLocationName: 'Gudang Jadi',
    statusId: 1,
    statusName: 'New',
    materials: [
        {
            id: 501,
            productDetailId: 1051,
            productCode: 'BB001',
            productName: 'Tepung Terigu',
            uomName: 'kg',
            formulaQty: 1.2,
            qty: 3,
            stockQty: 40,
            hpp: 15000,
            expiredDate: null,
            weightFactor: null,
            actualTotalQty: null,
        },
    ],
    results: [
        {
            id: 601,
            productDetailId: 2001,
            productCode: 'SL00048',
            productName: 'Tepung Sweet Mix',
            uomName: 'kg',
            formulaQty: 1,
            qty: 2.5,
            stockQty: null,
            hpp: 21000,
            expiredDate: '2026-12-01',
            weightFactor: null,
            actualTotalQty: 2.5,
        },
    ],
    stockUsed: false,
    createdBy: 'Budi Santoso',
    createdAt: '2026-11-01 08:15:00',
    editedBy: null,
    editedAt: null,
    authorizedBy: null,
    authorizedAt: null,
};

describe('Simple manufacturing detail', () => {
    it('shows the entry, its locations, materials and results', () => {
        render(<SimpleManufacturingShow entry={entry} />);

        expect(
            screen.getByRole('heading', { name: 'SM202611010001' }),
        ).toBeVisible();
        expect(screen.getByText('TEPUNG SWEET MIX')).toBeVisible();
        expect(screen.getByText('Gudang Bahan')).toBeVisible();
        expect(screen.getByText('Gudang Jadi')).toBeVisible();
        expect(screen.getByText(/Budi Santoso/)).toBeVisible();

        const materials = screen.getByRole('table', { name: 'Materials' });
        expect(within(materials).getByText('Tepung Terigu')).toBeVisible();
        expect(within(materials).getByText('15.000,00')).toBeVisible();

        const results = screen.getByRole('table', { name: 'Results' });
        expect(within(results).getByText('Tepung Sweet Mix')).toBeVisible();
        expect(within(results).getByText('01 Des 2026')).toBeVisible();
    });

    it('warns when the stock check says the stock was used', () => {
        render(
            <SimpleManufacturingShow entry={{ ...entry, stockUsed: true }} />,
        );

        expect(screen.getByRole('status')).toHaveTextContent(
            /stock .* has already been used/i,
        );
    });

    it('offers no actions without the permissions', () => {
        granted.permissions = ['esb.invoke'];
        render(<SimpleManufacturingShow entry={entry} />);

        expect(screen.queryByRole('button')).not.toBeInTheDocument();
        expect(
            screen.queryByRole('link', { name: 'Edit' }),
        ).not.toBeInTheDocument();
    });

    it('offers edit, authorize, reject (no reason) and delete on a new entry', async () => {
        granted.permissions = everything;
        render(<SimpleManufacturingShow entry={entry} />);

        expect(screen.getByRole('link', { name: 'Edit' })).toBeVisible();

        for (const name of ['Authorize', 'Reject', 'Delete']) {
            expect(screen.getByRole('button', { name })).toBeVisible();
        }

        // The vendor's reject takes no reason.
        await userEvent.click(screen.getByRole('button', { name: 'Reject' }));
        expect(screen.queryByLabelText(/Reason/)).not.toBeInTheDocument();
    });

    it('offers only delete once authorized', () => {
        granted.permissions = everything;
        render(
            <SimpleManufacturingShow
                entry={{ ...entry, statusId: 3, statusName: 'Authorized' }}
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

    it('offers nothing on a rejected entry', () => {
        granted.permissions = everything;
        render(
            <SimpleManufacturingShow
                entry={{ ...entry, statusId: 2, statusName: 'Rejected' }}
            />,
        );

        expect(screen.queryByRole('button')).not.toBeInTheDocument();
    });
});

const row: SimpleManufacturingSummary = {
    provider: 'esb',
    number: 'SM202611010001',
    date: '2026-11-01',
    bomId: 2429,
    bomCode: 'WIP001',
    bomName: 'TEPUNG SWEET MIX',
    typeId: 2,
    typeName: 'Disassembly',
    branchId: 3,
    branchName: 'Outlet Kemang',
    qty: 2.5,
    statusId: 1,
    statusName: 'New',
};

describe('Simple manufacturing list', () => {
    const props = {
        entries: [row],
        pagination: null,
        filters: {},
        statuses: [
            { id: 1, name: 'New' },
            { id: 3, name: 'Authorized' },
            { id: 2, name: 'Rejected' },
        ],
        types: [
            { id: 1, name: 'Assembly' },
            { id: 2, name: 'Disassembly' },
        ],
    };

    it('lists the entries with a link to each', () => {
        render(<SimpleManufacturingIndex {...props} />);

        const table = screen.getByRole('table', {
            name: 'Simple manufacturing',
        });
        expect(
            within(table).getByRole('link', { name: 'SM202611010001' }),
        ).toHaveAttribute('href', '/simple-manufacturing/SM202611010001');
        expect(within(table).getByText('Disassembly')).toBeVisible();
        expect(within(table).getByText('TEPUNG SWEET MIX')).toBeVisible();
    });

    it('offers a new entry and an import only with the manage permission', () => {
        granted.permissions = ['esb.invoke'];
        const { unmount } = render(<SimpleManufacturingIndex {...props} />);

        expect(
            screen.queryByRole('link', { name: 'New simple manufacturing' }),
        ).not.toBeInTheDocument();
        unmount();

        granted.permissions = everything;
        render(<SimpleManufacturingIndex {...props} />);

        expect(
            screen.getByRole('link', { name: 'New simple manufacturing' }),
        ).toHaveAttribute('href', '/simple-manufacturing/create');
        expect(screen.getByRole('link', { name: 'Import' })).toHaveAttribute(
            'href',
            '/imports/simple-manufacturing',
        );
    });

    it('offers its CSV with the filters, branch included', () => {
        render(
            <SimpleManufacturingIndex
                {...props}
                filters={{ page: 2, branchId: 3, typeId: 2 }}
            />,
        );

        expect(
            screen.getByRole('link', { name: 'Export CSV' }),
        ).toHaveAttribute(
            'href',
            '/simple-manufacturing/export?branchId=3&typeId=2',
        );
    });

    it('filters by branch, naming the branch from the rows', () => {
        render(
            <SimpleManufacturingIndex {...props} filters={{ branchId: 3 }} />,
        );

        expect(screen.getByLabelText('Branch')).toBeInTheDocument();
        expect(
            screen.getByRole('button', {
                name: 'Remove filter: Outlet Kemang',
            }),
        ).toBeVisible();
    });
});
