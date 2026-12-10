import { router } from '@inertiajs/react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import CustomerForm from '@/pages/customers/form';
import type { Customer, GreetingOption } from '@/types/master-data';

afterEach(() => {
    vi.restoreAllMocks();
});

const greetings: GreetingOption[] = [
    { value: 1, label: 'Bapak' },
    { value: 2, label: 'Ibu' },
];

const saved: Customer = {
    provider: 'esb',
    id: 41,
    name: 'PT Sentosa Abadi',
    code: 'C-041',
    categoryId: 2,
    paymentId: 2,
    paymentDueDays: 30,
    salesRepId: 8,
    receivableCoaNo: '1103.001',
    vatSubject: true,
    lockVat: false,
    npwp: null,
    taxName: null,
    address: 'Jl. Sudirman 1',
    block: null,
    number: null,
    rt: null,
    rw: null,
    subDistrict: null,
    district: null,
    city: 'Jakarta Selatan',
    state: null,
    country: null,
    zipCode: null,
    phone1: null,
    phone2: null,
    fax: null,
    notes: null,
    taxAddress: {
        referMain: true,
        address: null,
        block: null,
        number: null,
        rt: null,
        rw: null,
        subDistrict: null,
        district: null,
        city: null,
        state: null,
        country: null,
        zipCode: null,
        phone: null,
    },
    pics: [
        {
            id: 11,
            greetingId: 2,
            name: 'Rina',
            cellPhone: '0812000111',
            email: null,
            isDefault: true,
            sendSoEmail: true,
            active: true,
        },
    ],
    branches: [{ id: 21, name: 'Gudang Cikarang', active: true }],
    banks: [],
    active: true,
    createdBy: 'admin',
    createdAt: '2026-10-01 09:00:00',
    editedBy: null,
    editedAt: null,
};

describe('Customer form', () => {
    it('starts with one default contact whose greeting comes from the configured list', async () => {
        render(<CustomerForm customer={null} greetings={greetings} />);

        expect(
            screen.getByRole('heading', { name: 'New customer' }),
        ).toBeVisible();

        const contacts = screen.getByRole('table', { name: 'Contacts' });
        expect(within(contacts).getAllByRole('row')).toHaveLength(2);
        expect(
            within(contacts).getByRole('radio', {
                name: 'Default contact, row 1',
            }),
        ).toBeChecked();

        await userEvent.click(
            screen.getByRole('button', { name: 'Add contact' }),
        );
        expect(within(contacts).getAllByRole('row')).toHaveLength(3);
    });

    it('warns when no greeting is configured', () => {
        render(<CustomerForm customer={null} greetings={[]} />);

        expect(
            screen.getByText(/No contact greetings are configured/),
        ).toBeVisible();
    });

    it('sends every saved row back with its id on an edit', async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
        render(<CustomerForm customer={saved} greetings={greetings} />);

        expect(
            screen.getByRole('heading', { name: 'Edit PT Sentosa Abadi' }),
        ).toBeVisible();

        await userEvent.clear(screen.getByLabelText('City'));
        await userEvent.type(screen.getByLabelText('City'), 'Bekasi');
        await userEvent.click(
            screen.getByRole('button', { name: 'Save changes' }),
        );

        const [url, options] = visit.mock.calls[0];
        expect(url).toEqual(expect.stringMatching(/\/customers\/41$/));
        expect(options).toMatchObject({
            method: 'put',
            data: {
                name: 'PT Sentosa Abadi',
                city: 'Bekasi',
                paymentId: 2,
                pics: [
                    {
                        id: 11,
                        greetingId: 2,
                        name: 'Rina',
                        isDefault: true,
                    },
                ],
                branches: [{ id: 21, name: 'Gudang Cikarang', active: true }],
                banks: [],
                taxAddress: { referMain: true },
            },
        });
    });

    it("lets a contact keep the ERP's own no-email placeholder", async () => {
        const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
        render(
            <CustomerForm
                customer={{
                    ...saved,
                    pics: [{ ...saved.pics[0], email: '_@_._' }],
                }}
                greetings={greetings}
            />,
        );

        const email = screen.getByLabelText('Email, row 1');
        expect(email).toHaveValue('_@_._');
        expect(email).toBeValid();

        await userEvent.click(
            screen.getByRole('button', { name: 'Save changes' }),
        );

        expect(visit.mock.calls[0][1]).toMatchObject({
            data: { pics: [{ id: 11, email: '_@_._' }] },
        });
    });
});
