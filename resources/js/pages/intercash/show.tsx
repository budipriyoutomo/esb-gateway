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
} from '@/routes/intercash';
import {
    destroy as detachRoute,
    store as attachmentsRoute,
} from '@/routes/intercash/attachments';
import { store as decisionRoute } from '@/routes/intercash/decisions';
import type { Intercash } from '@/types/finance';
import { INTERCASH_STATUS } from '@/types/finance';

type Props = {
    transfer: Intercash;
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
 * Edit ([ESB-068]), authorize / reject / delete ([ESB-067]), offered by
 * permission. Only a new transfer is edited or decided; delete is offered on
 * every transfer, because which statuses the ERP deletes is not documented.
 * The vendor's reject takes no reason.
 */
function IntercashActions({ transfer }: Props) {
    const { can } = usePermissions();
    const invoke = can('esb.invoke');
    const manage = invoke && can('intercash.manage');
    const isNew = transfer.statusId === INTERCASH_STATUS.new;

    return (
        <>
            {manage && isNew && (
                <Button size="sm" variant="outline" asChild>
                    <Link href={editRoute(transfer.number).url}>Edit</Link>
                </Button>
            )}
            <ApprovalActions
                documentLabel="intercash transfer"
                number={transfer.number}
                decisionUrl={decisionRoute(transfer.number).url}
                deleteUrl={destroyRoute(transfer.number).url}
                canDecide={invoke && can('intercash.approve') && isNew}
                canDelete={manage}
            />
        </>
    );
}

/** Mirrors AttachIntercashFilesRequest::EXTENSIONS. */
const ATTACHMENT_TYPES = '.pdf,.bmp,.gif,.jpg,.jpeg,.png';

/**
 * Attach files or remove all of them ([ESB-069]). Files are attached only
 * while there are none: the ERP's upload would replace the current ones,
 * so they are removed first.
 */
function IntercashAttachments({ transfer }: Props) {
    const { can } = usePermissions();
    const count = transfer.attachments.length;

    return (
        <>
            <AttachmentActions
                name={transfer.number}
                count={count}
                canManage={can('esb.invoke') && can('intercash.manage')}
                uploadUrl={attachmentsRoute(transfer.number).url}
                deleteUrl={detachRoute(transfer.number).url}
                accept={ATTACHMENT_TYPES}
                uploadBlocked={
                    count > 0
                        ? 'The ERP would replace the current attachments with new files. Remove them first, then attach every file again.'
                        : null
                }
            />
            <AttachmentLinks urls={transfer.attachments} />
        </>
    );
}

/** One side of the transfer: where the money left, or where it arrived. */
function SideFields({
    id,
    title,
    branch,
    accountNumber,
    accountName,
    rate,
    total,
    currencySign,
}: {
    id: string;
    title: string;
    branch: string | null;
    accountNumber: string | null;
    accountName: string | null;
    rate: number | null;
    total: number | null;
    currencySign: string | null;
}) {
    return (
        <section className="grid gap-3" aria-labelledby={id}>
            <h2 id={id} className="text-base font-semibold">
                {title}
            </h2>
            <DetailFields>
                <DetailField label="Branch" value={branch} />
                <DetailField
                    label="Account"
                    value={joined(accountNumber, accountName)}
                />
                <DetailField
                    label="Rate"
                    value={rate === null ? null : formatQuantity(rate)}
                />
                <DetailField
                    label="Total"
                    value={
                        total === null
                            ? null
                            : formatAmount(total, currencySign)
                    }
                />
            </DetailFields>
        </section>
    );
}

/**
 * One intercash transfer ([ESB-066]): the source and destination accounts
 * with their currencies, rates and totals, and any other expenses, as the
 * ERP has them. Edit and attachment upload / delete come with S3–S4.
 */
export default function IntercashShow({ transfer }: Props) {
    const hasOtherExpenses =
        transfer.otherExpensesAccountNumber !== null ||
        (transfer.otherExpenses !== null && transfer.otherExpenses !== 0);

    return (
        <>
            <Head title={transfer.number} />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title={transfer.number}
                    description="Intercash transfer, read live from the ERP."
                    back={{ href: indexRoute().url, label: 'Intercash' }}
                    actions={
                        <>
                            <StatusBadge status={transfer.statusName} />
                            <IntercashActions transfer={transfer} />
                        </>
                    }
                />

                <DetailSummary
                    label="Intercash summary"
                    items={[
                        { label: 'Date', value: formatDate(transfer.date) },
                        {
                            label: 'Amount',
                            value: formatAmount(
                                transfer.amount,
                                transfer.sourceCurrencySign,
                            ),
                        },
                    ]}
                />

                <SideFields
                    id="from-heading"
                    title="From"
                    branch={transfer.sourceBranchName}
                    accountNumber={transfer.sourceAccountNumber}
                    accountName={transfer.sourceAccountName}
                    rate={transfer.sourceRate}
                    total={transfer.sourceTotal}
                    currencySign={transfer.sourceCurrencySign}
                />
                <SideFields
                    id="to-heading"
                    title="To"
                    branch={transfer.destinationBranchName}
                    accountNumber={transfer.destinationAccountNumber}
                    accountName={transfer.destinationAccountName}
                    rate={transfer.destinationRate}
                    total={transfer.destinationTotal}
                    currencySign={transfer.destinationCurrencySign}
                />

                <DetailFields>
                    {hasOtherExpenses && (
                        <DetailField
                            label="Other expenses"
                            value={
                                transfer.otherExpenses === null
                                    ? null
                                    : formatAmount(
                                          transfer.otherExpenses,
                                          transfer.sourceCurrencySign,
                                      )
                            }
                        />
                    )}
                    {hasOtherExpenses && (
                        <DetailField
                            label="Other expenses account"
                            value={joined(
                                transfer.otherExpensesAccountNumber,
                                transfer.otherExpensesAccountName,
                            )}
                        />
                    )}
                    <DetailField label="Notes" value={transfer.notes} />
                    <DetailField
                        label="Created"
                        value={byline(transfer.createdBy, transfer.createdAt)}
                    />
                    <DetailField
                        label="Last edited"
                        value={byline(transfer.editedBy, transfer.editedAt)}
                    />
                    <DetailField
                        label="Authorized"
                        value={byline(
                            transfer.authorizedBy,
                            transfer.authorizedAt,
                        )}
                    />
                </DetailFields>

                <IntercashAttachments transfer={transfer} />
            </div>
        </>
    );
}
