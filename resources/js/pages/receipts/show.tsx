import { Head, Link } from '@inertiajs/react';
import { ApprovalActions } from '@/components/approval-actions';
import { AttachmentActions } from '@/components/attachment-actions';
import { AttachmentLinks } from '@/components/attachment-links';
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
} from '@/routes/receipts';
import { store as attachmentsRoute } from '@/routes/receipts/attachments';
import { store as decisionRoute } from '@/routes/receipts/decisions';
import type { Receipt } from '@/types/finance';
import { RECEIPT_PAYMENT, RECEIPT_STATUS } from '@/types/finance';

type Props = {
    receipt: Receipt;
    /** Branch id → name, from the branch lookup; may be incomplete. */
    branchNames: Record<number, string>;
};

/** Mirrors AttachReceiptFilesRequest::EXTENSIONS. */
const ATTACHMENT_TYPES = '.pdf,.bmp,.gif,.jpg,.jpeg,.png';

/** Mirrors DecideReceiptRequest::REASON_MAX. */
const REASON_MAX = 500;

/** "Authorizes one pending receipt": new, or waiting for approval. */
const DECIDABLE: number[] = [
    RECEIPT_STATUS.new,
    RECEIPT_STATUS.waitingForApproval,
];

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

function branchName(
    names: Record<number, string>,
    id: number | null,
): string | null {
    return id === null ? null : (names[id] ?? `Branch #${id}`);
}

/**
 * Edit ([ESB-064]), authorize / reject (optional reason) / delete
 * ([ESB-063]), offered by permission. Edit on a new receipt only; decisions
 * on a pending one; delete on every receipt, because which statuses the ERP
 * deletes is not documented -- it refuses one it does not accept.
 */
function ReceiptActions({ receipt }: { receipt: Receipt }) {
    const { can } = usePermissions();
    const invoke = can('esb.invoke');
    const status = receipt.statusId;

    const manage = invoke && can('receipts.manage');

    return (
        <>
            {manage && status === RECEIPT_STATUS.new && (
                <Button size="sm" variant="outline" asChild>
                    <Link href={editRoute(receipt.number).url}>Edit</Link>
                </Button>
            )}
            <ApprovalActions
                documentLabel="receipt"
                number={receipt.number}
                decisionUrl={decisionRoute(receipt.number).url}
                deleteUrl={destroyRoute(receipt.number).url}
                canDecide={
                    invoke &&
                    can('receipts.approve') &&
                    status !== null &&
                    DECIDABLE.includes(status)
                }
                canDelete={manage}
                rejectReason={{ max: REASON_MAX, required: false }}
            />
        </>
    );
}

/**
 * Attach files ([ESB-065]) only while there are none: the ERP's upload
 * would replace the current ones. The vendor cannot remove them.
 */
function ReceiptAttachments({ receipt }: { receipt: Receipt }) {
    const { can } = usePermissions();
    const count = receipt.attachments.length;

    return (
        <>
            <AttachmentActions
                name={receipt.number}
                count={count}
                canManage={can('esb.invoke') && can('receipts.manage')}
                uploadUrl={attachmentsRoute(receipt.number).url}
                accept={ATTACHMENT_TYPES}
                uploadBlocked={
                    count > 0
                        ? 'The ERP would replace the current attachments with new files. Add files in the ERP.'
                        : null
                }
            />
            <AttachmentLinks urls={receipt.attachments} />
        </>
    );
}

function LinesTable({ receipt, branchNames }: Props) {
    return (
        <section className="grid gap-3" aria-labelledby="lines-heading">
            <h2 id="lines-heading" className="text-base font-semibold">
                Lines
            </h2>
            <Table aria-label="Lines">
                <TableHeader>
                    <TableRow>
                        <TableHead>Branch</TableHead>
                        <TableHead>Account</TableHead>
                        <TableHead>Description</TableHead>
                        <TableHead className="text-right">Amount</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {receipt.lines.length === 0 ? (
                        <TableRow>
                            <TableCell
                                colSpan={4}
                                className="text-muted-foreground"
                            >
                                None.
                            </TableCell>
                        </TableRow>
                    ) : (
                        receipt.lines.map((line, index) => (
                            <TableRow key={`${line.accountNumber}-${index}`}>
                                <TableCell>
                                    {branchName(branchNames, line.branchId) ??
                                        '—'}
                                </TableCell>
                                <TableCell>
                                    <div>
                                        {line.accountName ?? line.accountNumber}
                                    </div>
                                    {line.accountName && (
                                        <div className="text-muted-foreground font-mono text-xs">
                                            {line.accountNumber}
                                        </div>
                                    )}
                                </TableCell>
                                <TableCell>{line.description ?? '—'}</TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {formatAmount(line.amount)}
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
 * One receipt ([ESB-062]) with its account lines, as the ERP has it. The
 * total and due date are the ERP's. Edit and attachment upload come with
 * S3–S4.
 */
export default function ReceiptShow({ receipt, branchNames }: Props) {
    const credit = receipt.paymentId === RECEIPT_PAYMENT.credit;

    return (
        <>
            <Head title={receipt.number} />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title={receipt.number}
                    description="Receipt, read live from the ERP."
                    back={{ href: indexRoute().url, label: 'Receipts' }}
                    actions={
                        <>
                            <StatusBadge status={receipt.statusName} />
                            <ReceiptActions receipt={receipt} />
                        </>
                    }
                />

                <DetailSummary
                    label="Receipt summary"
                    items={[
                        { label: 'Date', value: formatDate(receipt.date) },
                        { label: 'Customer', value: receipt.customerName },
                        { label: 'Payment', value: receipt.paymentName },
                        {
                            label: 'Total',
                            value: formatAmount(
                                receipt.total,
                                receipt.currencySign,
                            ),
                        },
                    ]}
                />

                <DetailFields>
                    <DetailField
                        label="Branch"
                        value={branchName(branchNames, receipt.branchId)}
                    />
                    {receipt.cashAccountNumber !== null && (
                        <DetailField
                            label="Cash account"
                            value={joined(
                                receipt.cashAccountNumber,
                                receipt.cashAccountName,
                            )}
                        />
                    )}
                    {credit && (
                        <DetailField
                            label="Credit term"
                            value={
                                receipt.creditTermDays === null
                                    ? null
                                    : `${receipt.creditTermDays} days`
                            }
                        />
                    )}
                    {credit && (
                        <DetailField
                            label="Due date"
                            value={
                                receipt.dueDate === null
                                    ? null
                                    : formatDate(receipt.dueDate)
                            }
                        />
                    )}
                    {receipt.reference !== null && (
                        <DetailField
                            label="Reference"
                            value={receipt.reference}
                        />
                    )}
                    <DetailField
                        label="Currency"
                        value={joined(
                            receipt.currencyName,
                            receipt.rate === null || receipt.rate === 1
                                ? null
                                : `rate ${formatQuantity(receipt.rate)}`,
                        )}
                    />
                    <DetailField label="Notes" value={receipt.notes} />
                    <DetailField
                        label="Created"
                        value={byline(receipt.createdBy, receipt.createdAt)}
                    />
                    <DetailField
                        label="Last edited"
                        value={byline(receipt.editedBy, receipt.editedAt)}
                    />
                    <DetailField
                        label="Authorized"
                        value={byline(
                            receipt.authorizedBy,
                            receipt.authorizedAt,
                        )}
                    />
                </DetailFields>

                <LinesTable receipt={receipt} branchNames={branchNames} />
                <ReceiptAttachments receipt={receipt} />
            </div>
        </>
    );
}
