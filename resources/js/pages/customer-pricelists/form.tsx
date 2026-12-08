import { Head, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import InputError from '@/components/input-error';
import { LookupCombobox } from '@/components/lookup-combobox';
import { RecordForm, RecordFormField } from '@/components/record-form';
import { Button } from '@/components/ui/button';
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
import {
    index as customerPricelistsIndex,
    show as customerPricelistShow,
    store as storeRoute,
    update as updateRoute,
} from '@/routes/customer-pricelists';
import type { CustomerPricelist } from '@/types/master-data';

type Line = {
    key: number;
    productDetailId: number | null;
    label: string | null;
    price: number | null;
};

type FormData = {
    customerId: number | null;
    customerName: string;
    currencyId: number | null;
    priceDate: string;
    expireDate: string;
    lines: Line[];
};

let nextKey = 0;

function emptyLine(): Line {
    nextKey += 1;

    return { key: nextKey, productDetailId: null, label: null, price: null };
}

/** The ERP may send a time with the date; the field takes YYYY-MM-DD. */
function day(value: string | null): string {
    return value === null ? '' : value.slice(0, 10);
}

function initial(pricelist: CustomerPricelist | null): FormData {
    if (pricelist === null) {
        return {
            customerId: null,
            customerName: '',
            currencyId: null,
            priceDate: '',
            expireDate: '',
            lines: [emptyLine()],
        };
    }

    return {
        customerId: pricelist.customerId,
        customerName: pricelist.customerName ?? '',
        currencyId: pricelist.currencyId,
        priceDate: day(pricelist.priceDate),
        expireDate: day(pricelist.expireDate),
        lines: [
            {
                ...emptyLine(),
                productDetailId: pricelist.productDetailId,
                label:
                    [pricelist.productName, pricelist.unit]
                        .filter((part) => part !== null)
                        .join(' — ') || null,
                price: pricelist.price,
            },
        ],
    };
}

/**
 * Price products for a customer, or change one saved price ([ESB-070], S3).
 * A new pricelist may hold many products; the ERP saves one row each, and a
 * saved row is edited on its own, so an edit has exactly one product.
 */
export default function CustomerPricelistForm({
    pricelist,
}: {
    pricelist: CustomerPricelist | null;
}) {
    const form = useForm<FormData>(initial(pricelist));
    const errors = form.errors as Record<string, string | undefined>;
    const editing = pricelist !== null;
    const title = editing ? 'Edit customer price' : 'New customer pricelist';

    function setLine(key: number, changes: Partial<Line>) {
        form.setData(
            'lines',
            form.data.lines.map((line) =>
                line.key === key ? { ...line, ...changes } : line,
            ),
        );
    }

    function submit() {
        form.transform((data) => ({
            customerId: data.customerId,
            customerName: data.customerName,
            currencyId: data.currencyId,
            priceDate: data.priceDate,
            expireDate: data.expireDate,
            lines: data.lines.map((line) => ({
                productDetailId: line.productDetailId,
                price: line.price,
            })),
        }));

        if (pricelist) {
            form.put(updateRoute(pricelist.id).url);
        } else {
            form.post(storeRoute().url);
        }
    }

    return (
        <>
            <Head title={title} />

            <RecordForm
                title={title}
                description="Prices apply in the ERP as soon as they are saved."
                back={
                    pricelist
                        ? {
                              href: customerPricelistShow(pricelist.id),
                              label: pricelist.customerName ?? 'Customer price',
                          }
                        : {
                              href: customerPricelistsIndex(),
                              label: 'Customer pricelist',
                          }
                }
                cancelHref={
                    pricelist
                        ? customerPricelistShow(pricelist.id)
                        : customerPricelistsIndex()
                }
                submitLabel={editing ? 'Save changes' : 'Create pricelist'}
                onSubmit={submit}
                processing={form.processing}
                isDirty={form.isDirty}
                formError={errors.form}
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2">
                        <LookupCombobox
                            id="customerId"
                            label="Customer"
                            kind="customers"
                            value={
                                form.data.customerId === null
                                    ? null
                                    : String(form.data.customerId)
                            }
                            selectedLabel={pricelist?.customerName}
                            onChange={(option) =>
                                form.setData((data) => ({
                                    ...data,
                                    customerId: option
                                        ? Number(option.value)
                                        : null,
                                    customerName: option?.label ?? '',
                                }))
                            }
                            placeholder="Choose a customer"
                        />
                        <InputError message={errors.customerId} />
                    </div>
                    <div className="grid gap-2">
                        <LookupCombobox
                            id="currencyId"
                            label="Currency"
                            kind="currencies"
                            value={
                                form.data.currencyId === null
                                    ? null
                                    : String(form.data.currencyId)
                            }
                            selectedLabel={pricelist?.currencyName}
                            onChange={(option) =>
                                form.setData(
                                    'currencyId',
                                    option ? Number(option.value) : null,
                                )
                            }
                            placeholder="Choose a currency"
                        />
                        <InputError message={errors.currencyId} />
                    </div>
                    <RecordFormField
                        id="priceDate"
                        label="Price date"
                        error={errors.priceDate}
                    >
                        <Input
                            id="priceDate"
                            type="date"
                            required
                            value={form.data.priceDate}
                            onChange={(event) =>
                                form.setData('priceDate', event.target.value)
                            }
                        />
                    </RecordFormField>
                    <RecordFormField
                        id="expireDate"
                        label="Expires"
                        error={errors.expireDate}
                    >
                        <Input
                            id="expireDate"
                            type="date"
                            required
                            value={form.data.expireDate}
                            onChange={(event) =>
                                form.setData('expireDate', event.target.value)
                            }
                        />
                    </RecordFormField>
                </div>

                <div className="grid gap-3">
                    <Table aria-label="Prices">
                        <TableHeader>
                            <TableRow>
                                <TableHead>Product and unit</TableHead>
                                <TableHead className="w-40 text-right">
                                    Price
                                </TableHead>
                                {!editing && (
                                    <TableHead className="w-16">
                                        <span className="sr-only">Actions</span>
                                    </TableHead>
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {form.data.lines.map((line, index) => (
                                <TableRow key={line.key}>
                                    <TableCell className="align-top">
                                        <LookupCombobox
                                            id={`line-${line.key}-product`}
                                            label={`Product, line ${index + 1}`}
                                            kind="customer-pricelist-products"
                                            value={
                                                line.productDetailId === null
                                                    ? null
                                                    : String(
                                                          line.productDetailId,
                                                      )
                                            }
                                            selectedLabel={line.label}
                                            onChange={(option) =>
                                                setLine(line.key, {
                                                    productDetailId: option
                                                        ? Number(option.value)
                                                        : null,
                                                    label: option
                                                        ? [
                                                              option.label,
                                                              option.meta
                                                                  .uomName,
                                                          ]
                                                              .filter(Boolean)
                                                              .join(' — ')
                                                        : null,
                                                })
                                            }
                                            placeholder="Search products"
                                        />
                                        <InputError
                                            message={
                                                errors[
                                                    `lines.${index}.productDetailId`
                                                ]
                                            }
                                        />
                                    </TableCell>
                                    <TableCell className="align-top">
                                        <Label
                                            htmlFor={`line-${line.key}-price`}
                                            className="sr-only"
                                        >
                                            {`Price, line ${index + 1}`}
                                        </Label>
                                        <Input
                                            id={`line-${line.key}-price`}
                                            type="number"
                                            inputMode="decimal"
                                            min={0}
                                            step="0.0001"
                                            className="text-right"
                                            value={line.price ?? ''}
                                            onChange={(event) =>
                                                setLine(line.key, {
                                                    price:
                                                        event.target.value ===
                                                        ''
                                                            ? null
                                                            : Number(
                                                                  event.target
                                                                      .value,
                                                              ),
                                                })
                                            }
                                        />
                                        <InputError
                                            message={
                                                errors[`lines.${index}.price`]
                                            }
                                        />
                                    </TableCell>
                                    {!editing && (
                                        <TableCell className="align-top">
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                aria-label={`Remove line ${index + 1}`}
                                                disabled={
                                                    form.data.lines.length === 1
                                                }
                                                onClick={() =>
                                                    form.setData(
                                                        'lines',
                                                        form.data.lines.filter(
                                                            (l) =>
                                                                l.key !==
                                                                line.key,
                                                        ),
                                                    )
                                                }
                                            >
                                                <Trash2
                                                    className="size-4"
                                                    aria-hidden
                                                />
                                            </Button>
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                    <InputError message={errors.lines} />
                    {!editing && (
                        <div>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    form.setData('lines', [
                                        ...form.data.lines,
                                        emptyLine(),
                                    ])
                                }
                            >
                                <Plus className="size-4" aria-hidden />
                                Add product
                            </Button>
                        </div>
                    )}
                </div>
            </RecordForm>
        </>
    );
}
