import { Head, useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { RecordForm } from '@/components/record-form';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { payments as paymentsRoute } from '@/routes/pos-masters';
import { update } from '@/routes/pos-masters/payments/names';

type Props = {
    names: { paymentMethod: string; esbName: string | null; recaps: number }[];
};

/**
 * What the ESB calls each POS payment method (ADR-046), all on one page.
 * Names already entered are suggested, as several methods may share one.
 */
export default function PosPaymentNames({ names }: Props) {
    const form = useForm({
        names: names.map(({ paymentMethod, esbName }) => ({
            paymentMethod,
            esbName: esbName ?? '',
        })),
    });
    const { data } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const known = [
        ...new Set(names.flatMap(({ esbName }) => esbName ?? [])),
    ].sort();

    return (
        <>
            <Head title="POS masters · ESB payment method names" />

            <RecordForm
                title="ESB payment method names"
                description="Exactly as each payment method is named in the ESB, which refuses a name it does not have. Several POS methods may share one. Sales using a method left empty wait in the gateway."
                back={{ href: paymentsRoute(), label: 'POS payment methods' }}
                cancelHref={paymentsRoute()}
                submitLabel="Save names"
                onSubmit={() => {
                    form.put(update().url);
                }}
                processing={form.processing}
                isDirty={form.isDirty}
                formError={errors.names}
            >
                <datalist id="esb-payment-names">
                    {known.map((name) => (
                        <option key={name} value={name} />
                    ))}
                </datalist>

                <Table aria-label="ESB payment method names">
                    <TableHeader>
                        <TableRow>
                            <TableHead>POS payment method</TableHead>
                            <TableHead className="text-right">Recaps</TableHead>
                            <TableHead>ESB name</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {data.names.map((row, index) => (
                            <TableRow key={row.paymentMethod}>
                                <TableCell className="font-medium">
                                    {row.paymentMethod}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {names[index]?.recaps}
                                </TableCell>
                                <TableCell>
                                    <Label
                                        htmlFor={`esb-name-${index}`}
                                        className="sr-only"
                                    >
                                        {`ESB name of ${row.paymentMethod}`}
                                    </Label>
                                    <Input
                                        id={`esb-name-${index}`}
                                        list="esb-payment-names"
                                        maxLength={100}
                                        value={row.esbName}
                                        onChange={(event) => {
                                            form.setData(
                                                'names',
                                                data.names.map((other, i) =>
                                                    i === index
                                                        ? {
                                                              ...other,
                                                              esbName:
                                                                  event.target
                                                                      .value,
                                                          }
                                                        : other,
                                                ),
                                            );
                                        }}
                                    />
                                    <InputError
                                        message={
                                            errors[`names.${index}.esbName`]
                                        }
                                    />
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </RecordForm>
        </>
    );
}
