import { Head, useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { LookupCombobox } from '@/components/lookup-combobox';
import { RecordForm, RecordFormField } from '@/components/record-form';
import { Input } from '@/components/ui/input';
import { payments as paymentsRoute } from '@/routes/pos-masters';
import { store } from '@/routes/pos-masters/payments';
import type { PosPaymentRow } from '@/types/pos-master';

type Props = {
    payment: PosPaymentRow;
    /** The method already has an account for all outlets. */
    hasDefault: boolean;
    /** Outlets without an account of their own for this method. */
    outlets: { code: string; name: string | null }[];
};

/**
 * Give a POS payment method its ERP account (ADR-045, ADR-042): for every
 * outlet, or for one.
 */
export default function PosPaymentForm({
    payment,
    hasDefault,
    outlets,
}: Props) {
    const form = useForm({
        esbName: payment.esbName ?? '',
        outletCode: '',
        coaNo: '',
        coaName: '',
        merchantDiscountRate: '',
    });
    const { data } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const title = `Add ERP account for ${payment.paymentMethod}`;

    function submit() {
        if (hasDefault && data.outletCode === '') {
            form.setError('outletCode', 'Choose an outlet.');

            return;
        }

        form.transform((current) => ({
            ...current,
            outletCode: current.outletCode === '' ? null : current.outletCode,
        }));
        // The name may hold a slash: one path segment.
        form.post(store(encodeURIComponent(payment.paymentMethod)).url);
    }

    return (
        <>
            <Head title={title} />

            <RecordForm
                title={title}
                description="Push Sales sends the ESB name, account and rate for this payment method."
                back={{ href: paymentsRoute(), label: 'POS payment methods' }}
                cancelHref={paymentsRoute()}
                submitLabel="Add account"
                onSubmit={submit}
                processing={form.processing}
                isDirty={form.isDirty}
                formError={errors.form}
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <RecordFormField
                        id="esbName"
                        label="ESB payment method name"
                        error={errors.esbName}
                        hint="Exactly as it is named in the ESB, which refuses a name it does not have."
                    >
                        <Input
                            id="esbName"
                            required
                            maxLength={100}
                            value={data.esbName}
                            onChange={(event) =>
                                form.setData('esbName', event.target.value)
                            }
                        />
                    </RecordFormField>
                    <RecordFormField
                        id="outletCode"
                        label="Outlet"
                        error={errors.outletCode}
                        hint="An outlet's own account comes before the one for all outlets."
                    >
                        <select
                            id="outletCode"
                            className="border-input bg-background h-9 w-full rounded-md border px-3 text-sm"
                            value={data.outletCode}
                            onChange={(event) =>
                                form.setData('outletCode', event.target.value)
                            }
                        >
                            <option value="">
                                {hasDefault
                                    ? 'Choose an outlet'
                                    : 'All outlets (default)'}
                            </option>
                            {outlets.map((outlet) => (
                                <option key={outlet.code} value={outlet.code}>
                                    {outlet.name
                                        ? `${outlet.code} · ${outlet.name}`
                                        : outlet.code}
                                </option>
                            ))}
                        </select>
                    </RecordFormField>
                    <div className="grid content-start gap-2">
                        <LookupCombobox
                            id="coaNo"
                            label="ERP account"
                            kind="coa-accounts"
                            value={data.coaNo === '' ? null : data.coaNo}
                            selectedLabel={
                                data.coaNo === ''
                                    ? null
                                    : data.coaName
                                      ? `${data.coaNo} · ${data.coaName}`
                                      : data.coaNo
                            }
                            onChange={(option) =>
                                form.setData((current) => ({
                                    ...current,
                                    coaNo: option?.value ?? '',
                                    coaName: option?.label ?? '',
                                }))
                            }
                            placeholder="Search accounts"
                        />
                        <InputError message={errors.coaNo ?? errors.coaName} />
                    </div>
                    <RecordFormField
                        id="merchantDiscountRate"
                        label="Merchant discount rate (%)"
                        error={errors.merchantDiscountRate}
                        hint="0 when there is none, as for cash."
                    >
                        <Input
                            id="merchantDiscountRate"
                            inputMode="decimal"
                            value={data.merchantDiscountRate}
                            onChange={(event) =>
                                form.setData(
                                    'merchantDiscountRate',
                                    event.target.value,
                                )
                            }
                        />
                    </RecordFormField>
                </div>
            </RecordForm>
        </>
    );
}
