import { Head, Link } from '@inertiajs/react';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { ExportCsvButton, exportQuery } from '@/components/export-csv-button';
import { FilterBar } from '@/components/filter-bar';
import { ImportLinks } from '@/components/import-links';
import { ListPagination } from '@/components/list-pagination';
import { PageHeader } from '@/components/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFilterForm } from '@/hooks/use-filter-form';
import { usePermissions } from '@/hooks/use-permissions';
import { formatAmount, formatDate } from '@/lib/format';
import {
    create as createRoute,
    exportMethod as exportRoute,
    index as customerPricelistsIndex,
    show as customerPricelistShow,
} from '@/routes/customer-pricelists';
import type { CustomerPricelistEntry } from '@/types/master-data';
import type { Pagination, PagingFilters } from '@/types/pagination';

type Filters = PagingFilters & { customer?: string; product?: string };

type Props = {
    entries: CustomerPricelistEntry[];
    pagination: Pagination | null;
    filters: Filters;
};

const columns: DataTableColumn<CustomerPricelistEntry>[] = [
    {
        key: 'customer',
        header: 'Customer',
        className: 'font-medium',
        cell: (entry) =>
            entry.id !== null ? (
                <Link
                    href={customerPricelistShow(entry.id)}
                    className="underline-offset-4 hover:underline"
                >
                    {entry.customerName ?? `#${String(entry.id)}`}
                </Link>
            ) : (
                (entry.customerName ?? '—')
            ),
    },
    {
        key: 'product',
        header: 'Product',
        cell: (entry) => (
            <>
                <div>{entry.productName ?? '—'}</div>
                {entry.productCode && (
                    <div className="text-muted-foreground font-mono text-xs">
                        {entry.productCode}
                    </div>
                )}
            </>
        ),
    },
    { key: 'unit', header: 'Unit', cell: (entry) => entry.unit ?? '—' },
    {
        key: 'price',
        header: 'Price',
        align: 'right',
        cell: (entry) => formatAmount(entry.price, entry.currencyName),
    },
    {
        key: 'valid',
        header: 'Valid',
        className: 'text-muted-foreground',
        cell: (entry) =>
            entry.expireDate
                ? `${formatDate(entry.priceDate)} – ${formatDate(entry.expireDate)}`
                : `from ${formatDate(entry.priceDate)}`,
    },
];

/** Prices agreed per customer, read live from the ERP ([ESB-070]). */
export default function CustomerPricelistsIndex({
    entries,
    pagination,
    filters,
}: Props) {
    const { can } = usePermissions();
    const canManage = can('esb.invoke') && can('customer-pricelists.manage');
    const form = useFilterForm(customerPricelistsIndex().url, filters, [
        { key: 'customer', chip: (value) => `Customer “${value}”` },
        { key: 'product', chip: (value) => `Product “${value}”` },
    ]);

    return (
        <>
            <Head title="Customer pricelist" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="Customer pricelist"
                    description="Prices agreed per customer, read live from the ERP."
                    actions={
                        <>
                            <ExportCsvButton
                                href={
                                    exportRoute({ query: exportQuery(filters) })
                                        .url
                                }
                            />
                            <ImportLinks
                                canImport={canManage}
                                imports={[
                                    {
                                        kind: 'customer-pricelists',
                                        label: 'Import',
                                    },
                                ]}
                            />
                            {canManage && (
                                <Button size="sm" asChild>
                                    <Link href={createRoute()}>
                                        New customer pricelist
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                <FilterBar
                    id="customer-pricelist"
                    search={{
                        label: 'Customer',
                        value: form.values.customer!,
                        onChange: (value) => form.set('customer', value),
                        placeholder: 'Customer name',
                    }}
                    {...form.bar}
                    defaultAdvancedOpen={Boolean(filters.product)}
                >
                    <div className="grid w-full gap-1.5 sm:w-56">
                        <Label htmlFor="customer-pricelist-product">
                            Product name
                        </Label>
                        <Input
                            id="customer-pricelist-product"
                            value={form.values.product}
                            onChange={(event) => {
                                form.set('product', event.target.value);
                            }}
                        />
                    </div>
                </FilterBar>

                <DataTable
                    caption="Customer pricelist"
                    columns={columns}
                    rows={entries}
                    rowKey={(entry, index) =>
                        entry.id === null ? `row-${index}` : String(entry.id)
                    }
                    rowHref={(entry) =>
                        entry.id !== null
                            ? customerPricelistShow(entry.id).url
                            : null
                    }
                    empty="No customer prices matched. Try another customer or product."
                />

                <ListPagination
                    pagination={pagination}
                    noun="prices"
                    onPageChange={form.goToPage}
                />
            </div>
        </>
    );
}
