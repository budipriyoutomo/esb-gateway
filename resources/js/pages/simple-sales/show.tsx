import { Head, Link } from '@inertiajs/react';
import { ApprovalActions } from '@/components/approval-actions';
import {
    DetailField,
    DetailFields,
    DetailSummary,
} from '@/components/detail-fields';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { usePermissions } from '@/hooks/use-permissions';
import {
    formatAmount,
    formatDate,
    formatDateTime,
    formatQuantity,
} from '@/lib/format';
import {
    destroy as destroyRoute,
    edit as editRoute,
    index as indexRoute,
} from '@/routes/simple-sales';
import { store as decisionRoute } from '@/routes/simple-sales/decisions';
import type { SimpleSale } from '@/types/sales';
import { SIMPLE_SALE_STATUS } from '@/types/sales';

type Props = {
    sale: SimpleSale;
};

function byline(name: string | null, at: string | null): string | null {
    const parts = [name, at === null ? null : formatDateTime(at)].filter(
        (part) => part !== null,
    );

    return parts.length === 0 ? null : parts.join(' · ');
}

function joined(...parts: (string | null)[]): string | null {
    const present = parts.filter((part) => part !== null && part !== '');

    return present.length === 0 ? null : present.join(' · ');
}

/**
 * Edit, authorize / reject / delete ([ESB-059], [ESB-060]), offered by
 * permission. Only a new sale is decided or edited; delete is offered on
 * every sale, because which statuses the ERP deletes is not documented --
 * it refuses one it does not accept. The vendor's reject takes no reason.
 */
function SimpleSaleActions({ sale }: Props) {
    const { can } = usePermissions();
    const invoke = can('esb.invoke');
    const manage = invoke && can('simple-sales.manage');
    const isNew = sale.statusId === SIMPLE_SALE_STATUS.new;

    return (
        <>
            {manage && isNew && (
                <Button size="sm" variant="outline" asChild>
                    <Link href={editRoute(sale.number).url}>Edit</Link>
                </Button>
            )}
            <ApprovalActions
                documentLabel="simple sale"
                number={sale.number}
                decisionUrl={decisionRoute(sale.number).url}
                deleteUrl={destroyRoute(sale.number).url}
                canDecide={invoke && can('simple-sales.approve') && isNew}
                canDelete={manage}
            />
        </>
    );
}

function ItemsTable({ sale }: Props) {
    return (
        <section className="grid gap-3" aria-labelledby="items-heading">
            <h2 id="items-heading" className="text-base font-semibold">
                Items
            </h2>
            <Table aria-label="Items">
                <TableHeader>
                    <TableRow>
                        <TableHead>Product</TableHead>
                        <TableHead className="text-right">Qty</TableHead>
                        <TableHead>Unit</TableHead>
                        <TableHead className="text-right">Price</TableHead>
                        <TableHead className="text-right">Discount</TableHead>
                        <TableHead>Tax</TableHead>
                        <TableHead className="text-right">VAT</TableHead>
                        <TableHead className="text-right">Total</TableHead>
                        <TableHead>Notes</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {sale.lines.length === 0 ? (
                        <TableRow>
                            <TableCell
                                colSpan={9}
                                className="text-muted-foreground"
                            >
                                None.
                            </TableCell>
                        </TableRow>
                    ) : (
                        sale.lines.map((line, index) => (
                            <TableRow key={line.id ?? `line-${index}`}>
                                <TableCell>
                                    <div>
                                        {line.productName ??
                                            line.productCode ??
                                            '—'}
                                        {line.luxury === true && (
                                            <span className="text-muted-foreground ml-2 text-xs">
                                                (luxury)
                                            </span>
                                        )}
                                    </div>
                                    {line.productCode && line.productName && (
                                        <div className="text-muted-foreground font-mono text-xs">
                                            {line.productCode}
                                        </div>
                                    )}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {formatQuantity(line.qty)}
                                </TableCell>
                                <TableCell>{line.uomName ?? '—'}</TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {formatAmount(line.price)}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {line.discountPercent
                                        ? `${formatQuantity(line.discountPercent)}%`
                                        : formatAmount(line.discount)}
                                </TableCell>
                                <TableCell>{line.taxName ?? '—'}</TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {formatAmount(line.vatAmount)}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {formatAmount(line.total)}
                                </TableCell>
                                <TableCell>{line.notes ?? '—'}</TableCell>
                            </TableRow>
                        ))
                    )}
                </TableBody>
            </Table>
        </section>
    );
}

function CostsTable({ sale }: Props) {
    if (sale.costs.length === 0) {
        return null;
    }

    return (
        <section className="grid gap-3" aria-labelledby="costs-heading">
            <h2 id="costs-heading" className="text-base font-semibold">
                Additional costs
            </h2>
            <Table aria-label="Additional costs">
                <TableHeader>
                    <TableRow>
                        <TableHead>Account</TableHead>
                        <TableHead>Notes</TableHead>
                        <TableHead className="text-right">Amount</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {sale.costs.map((cost, index) => (
                        <TableRow key={cost.id ?? `cost-${index}`}>
                            <TableCell>
                                <div>
                                    {cost.accountName ?? cost.accountNumber}
                                </div>
                                {cost.accountName && (
                                    <div className="text-muted-foreground font-mono text-xs">
                                        {cost.accountNumber}
                                    </div>
                                )}
                            </TableCell>
                            <TableCell>{cost.notes ?? '—'}</TableCell>
                            <TableCell className="text-right tabular-nums">
                                {formatAmount(cost.amount)}
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </section>
    );
}

/**
 * One simple sale ([ESB-058]) with its items and additional costs, as the
 * ERP has it. Prices, taxes and totals are the ERP's figures.
 */
export default function SimpleSaleShow({ sale }: Props) {
    return (
        <>
            <Head title={sale.number} />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title={sale.number}
                    description="Simple sale, read live from the ERP."
                    back={{ href: indexRoute().url, label: 'Simple sales' }}
                    actions={
                        <>
                            <StatusBadge status={sale.statusName} />
                            <SimpleSaleActions sale={sale} />
                        </>
                    }
                />

                <DetailSummary
                    label="Simple sale summary"
                    items={[
                        { label: 'Date', value: formatDate(sale.date) },
                        { label: 'Customer', value: sale.customerName },
                        { label: 'Payment', value: sale.paymentName },
                        {
                            label: 'Total',
                            value: formatAmount(sale.total, sale.currencySign),
                        },
                    ]}
                />

                <DetailFields>
                    <DetailField label="Type" value={sale.typeName} />
                    <DetailField label="Branch" value={sale.branchName} />
                    <DetailField label="Location" value={sale.locationName} />
                    <DetailField
                        label="Customer branch"
                        value={sale.customerBranchName}
                    />
                    <DetailField
                        label="Customer address"
                        value={sale.customerAddress}
                    />
                    <DetailField
                        label="Contact"
                        value={joined(
                            sale.customerPicName,
                            sale.customerPicPhone,
                        )}
                    />
                    <DetailField
                        label="Sales representative"
                        value={sale.salesRepName}
                    />
                    {sale.cashAccountNumber !== null && (
                        <DetailField
                            label="Cash account"
                            value={joined(
                                sale.cashAccountNumber,
                                sale.cashAccountName,
                            )}
                        />
                    )}
                    <DetailField
                        label="Due"
                        value={
                            sale.dueDays === null
                                ? null
                                : `${sale.dueDays} days`
                        }
                    />
                    <DetailField
                        label="Rate"
                        value={
                            sale.rate === null
                                ? null
                                : formatQuantity(sale.rate)
                        }
                    />
                    <DetailField
                        label="VAT invoice"
                        value={sale.vatInvoiceNumber}
                    />
                    <DetailField
                        label="External number"
                        value={sale.externalNumber}
                    />
                    <DetailField
                        label="Additional costs"
                        value={
                            sale.costTotal === null
                                ? null
                                : formatAmount(
                                      sale.costTotal,
                                      sale.currencySign,
                                  )
                        }
                    />
                    <DetailField label="Notes" value={sale.notes} />
                    <DetailField label="Foot note" value={sale.footNote} />
                    <DetailField
                        label="Created"
                        value={byline(sale.createdBy, sale.createdAt)}
                    />
                    <DetailField
                        label="Last edited"
                        value={byline(sale.editedBy, sale.editedAt)}
                    />
                    <DetailField
                        label="Authorized"
                        value={byline(sale.authorizedBy, sale.authorizedAt)}
                    />
                </DetailFields>

                <ItemsTable sale={sale} />
                <CostsTable sale={sale} />
            </div>
        </>
    );
}
