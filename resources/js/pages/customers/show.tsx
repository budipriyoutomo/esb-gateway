import { Head } from '@inertiajs/react';
import { DataTable } from '@/components/data-table';
import { DetailField } from '@/components/detail-fields';
import { DetailTabs } from '@/components/detail-tabs';
import { RecordActions } from '@/components/record-actions';
import { ReferenceDataShow } from '@/components/reference-data-show';
import { Badge } from '@/components/ui/badge';
import { usePermissions } from '@/hooks/use-permissions';
import {
    destroy as destroyRoute,
    edit as editRoute,
    index as customersIndex,
    restore as restoreRoute,
} from '@/routes/customers';
import type { Customer, GreetingOption } from '@/types/master-data';

function yesNo(value: boolean): string {
    return value ? 'Yes' : 'No';
}

function joined(parts: (string | null)[]): string | null {
    const text = parts.filter((part) => part !== null).join(', ');

    return text === '' ? null : text;
}

/** One customer, read live from the ERP ([ESB-074]). */
export default function CustomerShow({
    customer,
    greetings,
}: {
    customer: Customer;
    greetings: GreetingOption[];
}) {
    const { can } = usePermissions();
    const name = customer.name || 'Customer';
    const greeting = (id: number | null) =>
        greetings.find((option) => option.value === id)?.label ??
        (id === null ? null : `#${id}`);
    const tax = customer.taxAddress;

    return (
        <>
            <Head title={name} />

            <ReferenceDataShow
                title={name}
                back={{ href: customersIndex(), label: 'Customers' }}
                record={customer}
                actions={
                    <RecordActions
                        kind="customer"
                        name={name}
                        active={customer.active}
                        canManage={can('esb.invoke') && can('customers.manage')}
                        editUrl={editRoute(customer.id).url}
                        urls={{
                            delete: destroyRoute(customer.id).url,
                            restore: restoreRoute(customer.id).url,
                        }}
                        warnings={{
                            delete: 'The ERP refuses while unfinished sales documents name this customer.',
                        }}
                    />
                }
                extra={
                    <DetailTabs
                        label="Customer sections"
                        tabs={[
                            {
                                value: 'contacts',
                                label: 'Contacts',
                                count: customer.pics.length,
                                content: (
                                    <DataTable
                                        caption="Customer contacts"
                                        columns={[
                                            {
                                                key: 'name',
                                                header: 'Name',
                                                cell: (pic) => (
                                                    <span className="flex items-center gap-2">
                                                        {[
                                                            greeting(
                                                                pic.greetingId,
                                                            ),
                                                            pic.name,
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' ') || '—'}
                                                        {pic.isDefault && (
                                                            <Badge variant="secondary">
                                                                Default
                                                            </Badge>
                                                        )}
                                                        {!pic.active && (
                                                            <Badge variant="outline">
                                                                Inactive
                                                            </Badge>
                                                        )}
                                                    </span>
                                                ),
                                            },
                                            {
                                                key: 'phone',
                                                header: 'Phone',
                                                cell: (pic) =>
                                                    pic.cellPhone ?? '—',
                                            },
                                            {
                                                key: 'email',
                                                header: 'Email',
                                                cell: (pic) => pic.email ?? '—',
                                            },
                                            {
                                                key: 'soEmail',
                                                header: 'Receives SO email',
                                                cell: (pic) =>
                                                    yesNo(pic.sendSoEmail),
                                            },
                                        ]}
                                        rows={customer.pics}
                                        rowKey={(pic, index) =>
                                            String(pic.id ?? `pic-${index}`)
                                        }
                                        empty="No contacts recorded in the ERP."
                                    />
                                ),
                            },
                            {
                                value: 'branches',
                                label: 'Branches',
                                count: customer.branches.length,
                                content: (
                                    <DataTable
                                        caption="Customer branches"
                                        columns={[
                                            {
                                                key: 'name',
                                                header: 'Branch',
                                                cell: (branch) =>
                                                    branch.name || '—',
                                            },
                                            {
                                                key: 'active',
                                                header: 'Status',
                                                cell: (branch) =>
                                                    branch.active
                                                        ? 'Active'
                                                        : 'Inactive',
                                            },
                                        ]}
                                        rows={customer.branches}
                                        rowKey={(branch, index) =>
                                            String(
                                                branch.id ?? `branch-${index}`,
                                            )
                                        }
                                        empty="No branches recorded in the ERP."
                                    />
                                ),
                            },
                            {
                                value: 'banks',
                                label: 'Bank accounts',
                                count: customer.banks.length,
                                content: (
                                    <DataTable
                                        caption="Customer bank accounts"
                                        columns={[
                                            {
                                                key: 'bank',
                                                header: 'Bank',
                                                cell: (bank) =>
                                                    bank.bankName ?? '—',
                                            },
                                            {
                                                key: 'holder',
                                                header: 'Account holder',
                                                cell: (bank) =>
                                                    bank.accountName ?? '—',
                                            },
                                            {
                                                key: 'number',
                                                header: 'Account number',
                                                className: 'font-mono text-xs',
                                                cell: (bank) =>
                                                    bank.accountNumber ?? '—',
                                            },
                                        ]}
                                        rows={customer.banks}
                                        rowKey={(bank, index) =>
                                            String(bank.id ?? `bank-${index}`)
                                        }
                                        empty="No bank accounts recorded in the ERP."
                                    />
                                ),
                            },
                        ]}
                    />
                }
            >
                <DetailField label="Code" value={customer.code} />
                <DetailField
                    label="Payment"
                    value={
                        customer.paymentId === 2
                            ? `Credit${customer.paymentDueDays === null ? '' : `, ${customer.paymentDueDays} days`}`
                            : 'Cash'
                    }
                />
                <DetailField
                    label="Receivable account"
                    value={customer.receivableCoaNo}
                />
                <DetailField
                    label="Address"
                    value={joined([
                        customer.address,
                        customer.city,
                        customer.state,
                        customer.zipCode,
                        customer.country,
                    ])}
                />
                <DetailField label="Phone" value={customer.phone1} />
                <DetailField label="Phone 2" value={customer.phone2} />
                <DetailField label="Fax" value={customer.fax} />
                <DetailField label="NPWP" value={customer.npwp} />
                <DetailField label="Tax name" value={customer.taxName} />
                <DetailField
                    label="Tax address"
                    value={
                        tax.referMain
                            ? 'Same as the address'
                            : joined([
                                  tax.address,
                                  tax.city,
                                  tax.state,
                                  tax.zipCode,
                                  tax.country,
                              ])
                    }
                />
                <DetailField
                    label="VAT subject"
                    value={yesNo(customer.vatSubject)}
                />
                <DetailField
                    label="VAT locked"
                    value={yesNo(customer.lockVat)}
                />
                <DetailField label="Notes" value={customer.notes} />
            </ReferenceDataShow>
        </>
    );
}
