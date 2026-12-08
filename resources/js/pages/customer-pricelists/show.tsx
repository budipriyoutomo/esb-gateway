import { Head } from '@inertiajs/react';
import { DetailField } from '@/components/detail-fields';
import { RecordActions } from '@/components/record-actions';
import { ReferenceDataShow } from '@/components/reference-data-show';
import { usePermissions } from '@/hooks/use-permissions';
import { formatAmount, formatDate } from '@/lib/format';
import {
    destroy as destroyRoute,
    edit as editRoute,
    index as customerPricelistsIndex,
} from '@/routes/customer-pricelists';
import type { CustomerPricelist } from '@/types/master-data';

/** One customer price ([ESB-070]). */
export default function CustomerPricelistShow({
    pricelist,
}: {
    pricelist: CustomerPricelist;
}) {
    const { can } = usePermissions();
    const title =
        [pricelist.customerName, pricelist.productName]
            .filter((part) => part !== null)
            .join(' — ') || `Customer price #${String(pricelist.id)}`;

    return (
        <>
            <Head title={title} />

            <ReferenceDataShow
                title={title}
                back={{
                    href: customerPricelistsIndex(),
                    label: 'Customer pricelist',
                }}
                record={pricelist}
                actions={
                    <RecordActions
                        kind="customer price"
                        name={title}
                        active={null}
                        canManage={
                            can('esb.invoke') &&
                            can('customer-pricelists.manage')
                        }
                        editUrl={editRoute(pricelist.id).url}
                        urls={{ delete: destroyRoute(pricelist.id).url }}
                    />
                }
            >
                <DetailField label="Customer" value={pricelist.customerName} />
                <DetailField label="Product" value={pricelist.productName} />
                <DetailField label="Unit" value={pricelist.unit} />
                <DetailField
                    label="Price"
                    value={formatAmount(
                        pricelist.price,
                        pricelist.currencyName,
                    )}
                />
                <DetailField
                    label="Price date"
                    value={
                        pricelist.priceDate
                            ? formatDate(pricelist.priceDate)
                            : null
                    }
                />
                <DetailField
                    label="Expires"
                    value={
                        pricelist.expireDate
                            ? formatDate(pricelist.expireDate)
                            : null
                    }
                />
            </ReferenceDataShow>
        </>
    );
}
