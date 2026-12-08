import { Head, Link } from '@inertiajs/react';
import { ReferenceDataIndex } from '@/components/reference-data-index';
import type { ReferenceDataFilters } from '@/components/reference-data-index';
import { Button } from '@/components/ui/button';
import { usePermissions } from '@/hooks/use-permissions';
import {
    create as createRoute,
    index as customersIndex,
    show as customersShow,
} from '@/routes/customers';
import type { CustomerSummary } from '@/types/master-data';
import type { Pagination } from '@/types/pagination';

type Props = {
    customers: CustomerSummary[];
    pagination: Pagination | null;
    filters: ReferenceDataFilters;
};

/** Customers, read live from the ERP ([ESB-074]). */
export default function CustomersIndex({
    customers,
    pagination,
    filters,
}: Props) {
    const { can } = usePermissions();

    return (
        <>
            <Head title="Customers" />

            <ReferenceDataIndex
                id="customers"
                actions={
                    can('esb.invoke') && can('customers.manage') ? (
                        <Button asChild>
                            <Link href={createRoute()}>New customer</Link>
                        </Button>
                    ) : undefined
                }
                title="Customers"
                description="Customers, read live from the ERP."
                url={customersIndex().url}
                filters={filters}
                pagination={pagination}
                rows={customers}
                columns={[
                    {
                        key: 'code',
                        header: 'Code',
                        className: 'font-mono text-xs',
                        cell: (customer) => customer.code ?? '—',
                    },
                    {
                        key: 'name',
                        header: 'Customer',
                        className: 'font-medium',
                        cell: (customer) =>
                            customer.id === null ? (
                                customer.name || '—'
                            ) : (
                                <Link
                                    href={customersShow(customer.id)}
                                    className="underline-offset-4 hover:underline"
                                >
                                    {customer.name || '—'}
                                </Link>
                            ),
                    },
                    {
                        key: 'category',
                        header: 'Category',
                        cell: (customer) => customer.categoryName ?? '—',
                    },
                    {
                        key: 'contact',
                        header: 'Contact',
                        className: 'text-muted-foreground',
                        cell: (customer) =>
                            [customer.picName, customer.picPhone]
                                .filter((part) => part !== null)
                                .join(' · ') || '—',
                    },
                    {
                        key: 'terms',
                        header: 'Payment due',
                        align: 'right',
                        cell: (customer) =>
                            customer.paymentDueDays === null
                                ? '—'
                                : `${customer.paymentDueDays} days`,
                    },
                ]}
                detailUrl={(id) => customersShow(id).url}
                noun="customers"
                searchPlaceholder="Customer name"
            />
        </>
    );
}
