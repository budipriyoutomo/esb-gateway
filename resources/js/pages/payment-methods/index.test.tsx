import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import * as lookups from '@/lib/lookups';
import PaymentMethodsIndex from '@/pages/payment-methods/index';

afterEach(() => {
    vi.restoreAllMocks();
});

const cash = {
    provider: 'esb',
    id: 9,
    code: 'CASH',
    name: 'Cash money',
    type: 'TUNAI',
};

describe('PaymentMethodsIndex', () => {
    it('asks for a branch first', () => {
        render(
            <PaymentMethodsIndex
                paymentMethods={null}
                notConfigured={false}
                filters={{}}
            />,
        );

        expect(
            screen.getByText('Choose a branch to see its payment methods.'),
        ).toBeInTheDocument();
        expect(screen.queryByRole('table')).not.toBeInTheDocument();
    });

    it('lists the payment methods of the branch', () => {
        render(
            <PaymentMethodsIndex
                paymentMethods={[cash]}
                notConfigured={false}
                filters={{ branchCode: 'OUT1' }}
            />,
        );

        expect(screen.getByText('Cash money')).toBeInTheDocument();
        expect(screen.getByText('TUNAI')).toBeInTheDocument();
    });

    it('says when the POS connection is not set up', () => {
        render(
            <PaymentMethodsIndex
                paymentMethods={null}
                notConfigured
                filters={{ branchCode: 'OUT1' }}
            />,
        );

        expect(screen.getByRole('alert')).toHaveTextContent(
            'The ESB POS connection is not set up',
        );
    });

    it('loads the chosen branch by its code', async () => {
        vi.spyOn(lookups, 'fetchLookup').mockResolvedValue({
            options: [
                { value: '2', label: 'Tangerang', code: 'OUT1', meta: {} },
            ],
            hasMore: false,
        });
        const get = vi.spyOn(router, 'get').mockImplementation(() => {});
        const user = userEvent.setup();

        render(
            <PaymentMethodsIndex
                paymentMethods={null}
                notConfigured={false}
                filters={{}}
            />,
        );
        await user.click(screen.getByRole('combobox', { name: 'Branch' }));
        await user.click(await screen.findByText(/Tangerang/));

        expect(get.mock.calls[0]?.[1]).toMatchObject({ branchCode: 'OUT1' });
    });
});
