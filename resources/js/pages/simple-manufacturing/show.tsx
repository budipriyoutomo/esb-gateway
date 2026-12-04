import { Head, Link } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import { ApprovalActions } from '@/components/approval-actions';
import {
    DetailField,
    DetailFields,
    DetailSummary,
} from '@/components/detail-fields';
import { PageHeader } from '@/components/page-header';
import { StatusBadge } from '@/components/status-badge';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
} from '@/routes/simple-manufacturing';
import { store as decisionRoute } from '@/routes/simple-manufacturing/decisions';
import type {
    SimpleManufacturing,
    SimpleManufacturingItem,
} from '@/types/production';
import { SIMPLE_MANUFACTURING_STATUS } from '@/types/production';

type Props = {
    entry: SimpleManufacturing;
};

/** The vendor deletes a new or an authorized entry (not one whose stock was used). */
const DELETABLE: number[] = [
    SIMPLE_MANUFACTURING_STATUS.new,
    SIMPLE_MANUFACTURING_STATUS.authorized,
];

function byline(name: string | null, at: string | null): string | null {
    const parts = [name, at === null ? null : formatDateTime(at)].filter(
        (part) => part !== null,
    );

    return parts.length === 0 ? null : parts.join(' · ');
}

function product(item: SimpleManufacturingItem): string {
    return item.productName ?? item.productCode ?? '—';
}

/**
 * Edit, authorize / reject / delete ([ESB-055], [ESB-056]), offered by
 * permission and by the statuses the vendor documents: only a new entry is
 * decided or edited. The vendor's reject takes no reason.
 */
function SimpleManufacturingActions({ entry }: Props) {
    const { can } = usePermissions();
    const invoke = can('esb.invoke');
    const manage = invoke && can('simple-manufacturing.manage');
    const isNew = entry.statusId === SIMPLE_MANUFACTURING_STATUS.new;

    return (
        <>
            {manage && isNew && (
                <Button size="sm" variant="outline" asChild>
                    <Link href={editRoute(entry.number).url}>Edit</Link>
                </Button>
            )}
            <ApprovalActions
                documentLabel="simple manufacturing entry"
                number={entry.number}
                decisionUrl={decisionRoute(entry.number).url}
                deleteUrl={destroyRoute(entry.number).url}
                canDecide={
                    invoke && can('simple-manufacturing.approve') && isNew
                }
                canDelete={
                    manage &&
                    entry.statusId !== null &&
                    DELETABLE.includes(entry.statusId)
                }
            />
        </>
    );
}

function ItemsTable({
    label,
    items,
    kind,
}: {
    label: string;
    items: SimpleManufacturingItem[];
    kind: 'materials' | 'results';
}) {
    const materials = kind === 'materials';

    return (
        <section className="grid gap-3" aria-labelledby={`${kind}-heading`}>
            <h2 id={`${kind}-heading`} className="text-base font-semibold">
                {label}
            </h2>
            <Table aria-label={label}>
                <TableHeader>
                    <TableRow>
                        <TableHead>Product</TableHead>
                        <TableHead>Unit</TableHead>
                        <TableHead className="text-right">
                            Formula qty
                        </TableHead>
                        <TableHead className="text-right">Qty</TableHead>
                        {materials ? (
                            <TableHead className="text-right">Stock</TableHead>
                        ) : (
                            <>
                                <TableHead className="text-right">
                                    Weight factor
                                </TableHead>
                                <TableHead>Expires</TableHead>
                            </>
                        )}
                        <TableHead className="text-right">HPP</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {items.length === 0 ? (
                        <TableRow>
                            <TableCell
                                colSpan={materials ? 6 : 7}
                                className="text-muted-foreground"
                            >
                                None.
                            </TableCell>
                        </TableRow>
                    ) : (
                        items.map((item, index) => (
                            <TableRow key={item.id ?? `${kind}-${index}`}>
                                <TableCell>
                                    <div>{product(item)}</div>
                                    {item.productCode && item.productName && (
                                        <div className="text-muted-foreground font-mono text-xs">
                                            {item.productCode}
                                        </div>
                                    )}
                                </TableCell>
                                <TableCell>{item.uomName ?? '—'}</TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {formatQuantity(item.formulaQty)}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {formatQuantity(item.qty)}
                                </TableCell>
                                {materials ? (
                                    <TableCell className="text-right tabular-nums">
                                        {formatQuantity(item.stockQty)}
                                    </TableCell>
                                ) : (
                                    <>
                                        <TableCell className="text-right tabular-nums">
                                            {formatQuantity(item.weightFactor)}
                                        </TableCell>
                                        <TableCell>
                                            {formatDate(item.expiredDate)}
                                        </TableCell>
                                    </>
                                )}
                                <TableCell className="text-right tabular-nums">
                                    {formatAmount(item.hpp)}
                                </TableCell>
                            </TableRow>
                        ))
                    )}
                </TableBody>
            </Table>
        </section>
    );
}

/**
 * One simple manufacturing entry ([ESB-054]) with the materials it used and
 * the results it made, as the ERP has them. Quantities and HPP are the
 * ERP's figures.
 */
export default function SimpleManufacturingShow({ entry }: Props) {
    return (
        <>
            <Head title={entry.number} />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title={entry.number}
                    description="Simple manufacturing, read live from the ERP."
                    back={{
                        href: indexRoute().url,
                        label: 'Simple manufacturing',
                    }}
                    actions={
                        <>
                            <StatusBadge status={entry.statusName} />
                            <SimpleManufacturingActions entry={entry} />
                        </>
                    }
                />

                {entry.stockUsed === true && (
                    <Alert role="status">
                        <TriangleAlert aria-hidden />
                        <AlertDescription>
                            The stock this entry made has already been used by
                            another transaction. The ERP may refuse to delete
                            it.
                        </AlertDescription>
                    </Alert>
                )}

                <DetailSummary
                    label="Simple manufacturing summary"
                    items={[
                        { label: 'Date', value: formatDate(entry.date) },
                        { label: 'Type', value: entry.typeName },
                        { label: 'Bill of material', value: entry.bomName },
                        {
                            label: 'Quantity',
                            value:
                                entry.qty === null
                                    ? null
                                    : [formatQuantity(entry.qty), entry.uomName]
                                          .filter(Boolean)
                                          .join(' '),
                        },
                    ]}
                />

                <DetailFields>
                    <DetailField label="Branch" value={entry.branchName} />
                    <DetailField
                        label="Product"
                        value={entry.productName ?? entry.productCode}
                    />
                    <DetailField
                        label="Origin location"
                        value={entry.originLocationName}
                    />
                    <DetailField
                        label="Destination location"
                        value={entry.destinationLocationName}
                    />
                    <DetailField label="BOM code" value={entry.bomCode} />
                    <DetailField label="Notes" value={entry.notes} />
                    <DetailField
                        label="Created"
                        value={byline(entry.createdBy, entry.createdAt)}
                    />
                    <DetailField
                        label="Last edited"
                        value={byline(entry.editedBy, entry.editedAt)}
                    />
                    <DetailField
                        label="Authorized"
                        value={byline(entry.authorizedBy, entry.authorizedAt)}
                    />
                </DetailFields>

                <ItemsTable
                    label="Materials"
                    items={entry.materials}
                    kind="materials"
                />
                <ItemsTable
                    label="Results"
                    items={entry.results}
                    kind="results"
                />
            </div>
        </>
    );
}
