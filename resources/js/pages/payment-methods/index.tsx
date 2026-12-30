import { Head } from '@inertiajs/react';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { FilterBar } from '@/components/filter-bar';
import { LookupCombobox } from '@/components/lookup-combobox';
import { PageHeader } from '@/components/page-header';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { useFilterForm } from '@/hooks/use-filter-form';
import { index as paymentMethodsIndex } from '@/routes/payment-methods';
import type { PaymentMethod } from '@/types/payment-method';

type Props = {
    /** Null when nothing was read: no branch chosen, or not set up. */
    paymentMethods: PaymentMethod[] | null;
    /** The ESB POS family has no host or credential of its own. */
    notConfigured: boolean;
    filters: { branchCode?: string; search?: string };
};

const columns: DataTableColumn<PaymentMethod>[] = [
    {
        key: 'name',
        header: 'Name',
        className: 'font-medium',
        cell: (method) => method.name,
    },
    {
        key: 'code',
        header: 'Code',
        className: 'font-mono text-xs',
        cell: (method) => method.code ?? '—',
    },
    {
        key: 'type',
        header: 'Type',
        cell: (method) => method.type ?? '—',
    },
];

/**
 * The payment methods the ESB has for one branch ([ESB-028]). Read-only:
 * they are created and changed in the ESB.
 */
export default function PaymentMethodsIndex({
    paymentMethods,
    notConfigured,
    filters,
}: Props) {
    const form = useFilterForm(paymentMethodsIndex().url, filters, [
        { key: 'branchCode', chip: (value) => `Branch ${value}` },
        { key: 'search', chip: (value) => `“${value}”` },
    ]);

    return (
        <>
            <Head title="Payment methods" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="Payment methods"
                    description="A branch's POS payment methods, read live from ESB OMS. They are created and changed in the ESB."
                />

                <div className="max-w-sm">
                    <LookupCombobox
                        id="payment-methods-branch"
                        label="Branch"
                        kind="branches"
                        value={form.values.branchCode || null}
                        selectedLabel={form.values.branchCode || null}
                        onChange={(option) => {
                            // The ESB asks for the code, not the id.
                            const branchCode = option?.code ?? '';
                            form.set('branchCode', branchCode);
                            form.apply({ ...form.values, branchCode });
                        }}
                        placeholder="Search branches"
                    />
                </div>

                <FilterBar
                    id="payment-methods"
                    search={{
                        label: 'Payment method',
                        value: form.values.search!,
                        onChange: (value) => form.set('search', value),
                        placeholder: 'Name, code or type',
                    }}
                    {...form.bar}
                />

                {notConfigured && (
                    <Alert variant="destructive">
                        <AlertTitle>
                            The ESB POS connection is not set up
                        </AlertTitle>
                        <AlertDescription>
                            Ask an administrator to set the base URL of the
                            &ldquo;pos&rdquo; family and its backend username
                            and password (Basic auth) under ESB connections.
                        </AlertDescription>
                    </Alert>
                )}

                {paymentMethods !== null ? (
                    <DataTable
                        caption="Payment methods"
                        columns={columns}
                        rows={paymentMethods}
                        rowKey={(method, index) =>
                            `${String(method.id)}-${String(index)}`
                        }
                        empty="No payment methods matched."
                    />
                ) : (
                    !notConfigured && (
                        <p className="text-muted-foreground text-sm">
                            Choose a branch to see its payment methods.
                        </p>
                    )
                )}
            </div>
        </>
    );
}
