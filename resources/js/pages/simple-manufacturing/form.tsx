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
import type { LookupOption } from '@/lib/lookups';
import {
    index as indexRoute,
    show as showRoute,
    store as storeRoute,
    update as updateRoute,
} from '@/routes/simple-manufacturing';
import type {
    SimpleManufacturing,
    SimpleManufacturingCosting,
    SimpleManufacturingItem,
} from '@/types/production';
import { SIMPLE_MANUFACTURING_TYPE } from '@/types/production';

type Props = {
    entry: SimpleManufacturing | null;
    /** config('esb.simple_manufacturing.costing'): only a default. */
    defaultCosting: SimpleManufacturingCosting;
};

type Picked = { id: number | null; label: string | null };

type TypeId = 1 | 2;

/**
 * A product made, a result got, or a material used. `qty` is the quantity
 * made (actual assembly) or the total qty (actual material / result).
 */
type Row = {
    key: number;
    /** The ERP's row this one replaces. */
    id: number | null;
    product: Picked;
    qty: number | null;
    expiredDate: string;
    weightFactor: number | null;
};

type FormData = {
    costing: SimpleManufacturingCosting;
    type: TypeId;
    branch: Picked;
    origin: Picked;
    destination: Picked;
    date: string;
    bom: Picked;
    qty: number | null;
    notes: string;
    outputs: Row[];
    materials: Row[];
};

/** Mirrors SaveSimpleManufacturingRequest. */
const NOTES_MAX = 1000;

const NONE: Picked = { id: null, label: null };

let nextKey = 0;

function emptyRow(): Row {
    nextKey += 1;

    return {
        key: nextKey,
        id: null,
        product: NONE,
        qty: null,
        expiredDate: '',
        weightFactor: null,
    };
}

function rowFrom(item: SimpleManufacturingItem): Row {
    return {
        ...emptyRow(),
        id: item.id,
        product:
            item.productDetailId === null
                ? NONE
                : {
                      id: item.productDetailId,
                      label: item.productName ?? item.productCode,
                  },
        qty: item.qty,
        expiredDate: day(item.expiredDate),
        weightFactor: item.weightFactor,
    };
}

function picked(id: number | null, label: string | null): Picked {
    return id === null ? NONE : { id, label };
}

/** The ERP may send a time with the date; the field takes YYYY-MM-DD. */
function day(value: string | null): string {
    return value === null ? '' : value.slice(0, 10);
}

function fromOption(option: LookupOption | null): Picked {
    return option === null
        ? NONE
        : { id: Number(option.value), label: option.label };
}

function asType(id: number | null): TypeId {
    return id === SIMPLE_MANUFACTURING_TYPE.disassembly ? 2 : 1;
}

function initial(
    entry: SimpleManufacturing | null,
    costing: SimpleManufacturingCosting,
): FormData {
    if (entry === null) {
        return {
            costing,
            type: 1,
            branch: NONE,
            origin: NONE,
            destination: NONE,
            date: '',
            bom: NONE,
            qty: null,
            notes: '',
            outputs: [emptyRow()],
            materials: [emptyRow()],
        };
    }

    const outputs = entry.results.map(rowFrom);
    const materials = entry.materials.map(rowFrom);

    return {
        costing,
        type: asType(entry.typeId),
        branch: picked(entry.branchId, entry.branchName),
        origin: picked(entry.originLocationId, entry.originLocationName),
        destination: picked(
            entry.destinationLocationId,
            entry.destinationLocationName,
        ),
        date: day(entry.date),
        bom: picked(entry.bomId, entry.bomName),
        qty: entry.qty,
        notes: entry.notes ?? '',
        outputs: outputs.length > 0 ? outputs : [emptyRow()],
        materials: materials.length > 0 ? materials : [emptyRow()],
    };
}

function takesMaterials(data: FormData): boolean {
    return data.costing === 'actual' && data.type === 1;
}

/** What the server's SaveSimpleManufacturingRequest takes. */
function payload(data: FormData) {
    const outputs = data.type === 1 ? data.outputs.slice(0, 1) : data.outputs;

    return {
        costing: data.costing,
        type: data.type,
        branchId: data.branch.id,
        originLocationId: data.origin.id,
        destinationLocationId: data.destination.id,
        date: data.date,
        bomId: data.bom.id,
        qty: data.qty,
        notes: data.notes,
        outputs: outputs.map((row) => ({
            id: row.id,
            productDetailId: row.product.id,
            qty: row.qty,
            expiredDate: row.expiredDate === '' ? null : row.expiredDate,
            weightFactor: row.weightFactor,
        })),
        materials: takesMaterials(data)
            ? data.materials.map((row) => ({
                  id: row.id,
                  productDetailId: row.product.id,
                  qty: row.qty,
              }))
            : [],
    };
}

/** A number input's value: '' is "not given". */
function numberOrNull(value: string): number | null {
    return value === '' ? null : Number(value);
}

function NumberField({
    id,
    label,
    value,
    onChange,
    error,
    srOnly = false,
}: {
    id: string;
    label: string;
    value: number | null;
    onChange: (value: number | null) => void;
    error?: string;
    srOnly?: boolean;
}) {
    return (
        <div className="grid gap-1.5">
            <Label htmlFor={id} className={srOnly ? 'sr-only' : undefined}>
                {label}
            </Label>
            <Input
                id={id}
                type="number"
                inputMode="decimal"
                step="0.0001"
                min={0}
                className="text-right"
                value={value ?? ''}
                onChange={(event) => onChange(numberOrNull(event.target.value))}
            />
            <InputError message={error} />
        </div>
    );
}

function Choice<T extends string | number>({
    name,
    legend,
    options,
    value,
    onChange,
    disabled = false,
    error,
}: {
    name: string;
    legend: string;
    options: { value: T; label: string }[];
    value: T;
    onChange: (value: T) => void;
    disabled?: boolean;
    error?: string;
}) {
    return (
        <fieldset className="grid gap-2">
            <legend className="text-sm font-medium">{legend}</legend>
            <div className="flex flex-wrap gap-4">
                {options.map((option) => {
                    const id = `${name}-${option.value}`;

                    return (
                        <div key={id} className="flex items-center gap-2">
                            <input
                                id={id}
                                type="radio"
                                name={name}
                                className="size-4"
                                checked={value === option.value}
                                disabled={disabled}
                                onChange={() => onChange(option.value)}
                            />
                            <Label htmlFor={id}>{option.label}</Label>
                        </div>
                    );
                })}
            </div>
            <InputError message={error} />
        </fieldset>
    );
}

/**
 * Create or edit a simple manufacturing entry ([ESB-056], S3): an assembly
 * makes one product from a bill of material, a disassembly breaks one into
 * results. Only one costing variant works in the ERP company (its "material
 * usage" setting): Standard takes the BOM's formula, Actual takes the
 * quantities actually used (assembly) or the weight factor of each result
 * (disassembly). The ERP refuses the variant it does not allow, and checks
 * the BOM, the stock and the locations; its refusals come back on the
 * fields they name. An entry's type cannot change once it is made.
 */
export default function SimpleManufacturingForm({
    entry,
    defaultCosting,
}: Props) {
    const form = useForm<FormData>(initial(entry, defaultCosting));
    const errors = form.errors as Record<string, string | undefined>;
    const { data } = form;
    const title = entry ? `Edit ${entry.number}` : 'New simple manufacturing';
    const backHref = entry ? showRoute(entry.number).url : indexRoute().url;
    const actual = data.costing === 'actual';
    const assembly = data.type === 1;
    const output = data.outputs[0];

    function setRow(
        list: 'outputs' | 'materials',
        key: number,
        changes: Partial<Row>,
    ) {
        form.setData(
            list,
            data[list].map((row) =>
                row.key === key ? { ...row, ...changes } : row,
            ),
        );
    }

    function removeRow(list: 'outputs' | 'materials', key: number) {
        form.setData(
            list,
            data[list].filter((row) => row.key !== key),
        );
    }

    function submit() {
        form.transform((current) => payload(current));

        if (entry) {
            form.put(updateRoute(entry.number).url);
        } else {
            form.post(storeRoute().url);
        }
    }

    return (
        <>
            <Head title={title} />

            <RecordForm
                title={title}
                description="Saved in the ERP straight away; it still has to be authorized there."
                back={{
                    href: backHref,
                    label: entry ? entry.number : 'Simple manufacturing',
                }}
                cancelHref={backHref}
                submitLabel={entry ? 'Save changes' : 'Create entry'}
                onSubmit={submit}
                processing={form.processing}
                isDirty={form.isDirty}
                formError={errors.form}
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <Choice<SimpleManufacturingCosting>
                        name="costing"
                        legend="Costing"
                        options={[
                            { value: 'standard', label: 'Standard' },
                            { value: 'actual', label: 'Actual costing' },
                        ]}
                        value={data.costing}
                        onChange={(costing) => form.setData('costing', costing)}
                        error={errors.costing}
                    />
                    <Choice<TypeId>
                        name="type"
                        legend="Type"
                        options={[
                            { value: 1, label: 'Assembly' },
                            { value: 2, label: 'Disassembly' },
                        ]}
                        value={data.type}
                        onChange={(type) => form.setData('type', type)}
                        disabled={entry !== null}
                        error={errors.type}
                    />
                </div>
                <p className="text-muted-foreground text-sm">
                    The ERP accepts only the costing its material usage setting
                    allows.
                </p>

                <div className="grid gap-4 sm:grid-cols-2">
                    <RecordFormField id="date" label="Date" error={errors.date}>
                        <Input
                            id="date"
                            type="date"
                            required
                            value={data.date}
                            onChange={(event) =>
                                form.setData('date', event.target.value)
                            }
                        />
                    </RecordFormField>
                    <div className="grid gap-1.5">
                        <LookupCombobox
                            id="branch"
                            label="Branch"
                            kind="branches"
                            value={
                                data.branch.id === null
                                    ? null
                                    : String(data.branch.id)
                            }
                            selectedLabel={data.branch.label}
                            onChange={(option) =>
                                form.setData({
                                    ...data,
                                    branch: fromOption(option),
                                    // Locations belong to a branch.
                                    origin: NONE,
                                    destination: NONE,
                                })
                            }
                            placeholder="Search branches"
                        />
                        <InputError message={errors.branchId} />
                    </div>
                    <div className="grid gap-1.5">
                        <LookupCombobox
                            id="origin"
                            label="Origin location"
                            kind="locations"
                            branchId={data.branch.id}
                            value={
                                data.origin.id === null
                                    ? null
                                    : String(data.origin.id)
                            }
                            selectedLabel={data.origin.label}
                            onChange={(option) =>
                                form.setData('origin', fromOption(option))
                            }
                            placeholder="Where the materials are"
                        />
                        <InputError message={errors.originLocationId} />
                    </div>
                    <div className="grid gap-1.5">
                        <LookupCombobox
                            id="destination"
                            label="Destination location"
                            kind="locations"
                            branchId={data.branch.id}
                            value={
                                data.destination.id === null
                                    ? null
                                    : String(data.destination.id)
                            }
                            selectedLabel={data.destination.label}
                            onChange={(option) =>
                                form.setData('destination', fromOption(option))
                            }
                            placeholder="Where the results go"
                        />
                        <InputError message={errors.destinationLocationId} />
                    </div>
                    <div className="grid gap-1.5">
                        <LookupCombobox
                            id="bom"
                            label="Bill of material"
                            kind="bills-of-material"
                            value={
                                data.bom.id === null
                                    ? null
                                    : String(data.bom.id)
                            }
                            selectedLabel={data.bom.label}
                            onChange={(option) =>
                                form.setData('bom', fromOption(option))
                            }
                            placeholder="Search bills of material"
                        />
                        <InputError message={errors.bomId} />
                    </div>
                    <NumberField
                        id="qty"
                        label="Quantity"
                        value={data.qty}
                        onChange={(qty) => form.setData('qty', qty)}
                        error={errors.qty}
                    />
                    <RecordFormField
                        id="notes"
                        label="Notes"
                        error={errors.notes}
                    >
                        <Input
                            id="notes"
                            maxLength={NOTES_MAX}
                            value={data.notes}
                            onChange={(event) =>
                                form.setData('notes', event.target.value)
                            }
                        />
                    </RecordFormField>
                </div>

                {assembly ? (
                    <section
                        className="grid gap-4 sm:grid-cols-2"
                        aria-label="Assembly result"
                    >
                        <div className="grid gap-1.5">
                            <LookupCombobox
                                id="output-product"
                                label="Product to make"
                                kind="product-details"
                                value={
                                    output.product.id === null
                                        ? null
                                        : String(output.product.id)
                                }
                                selectedLabel={output.product.label}
                                onChange={(option) =>
                                    setRow('outputs', output.key, {
                                        product: fromOption(option),
                                    })
                                }
                                placeholder="Search products"
                            />
                            <InputError
                                message={
                                    errors['outputs.0.productDetailId'] ??
                                    errors.outputs
                                }
                            />
                        </div>
                        <RecordFormField
                            id="output-expiry"
                            label="Expiry date"
                            error={errors['outputs.0.expiredDate']}
                        >
                            <Input
                                id="output-expiry"
                                type="date"
                                value={output.expiredDate}
                                onChange={(event) =>
                                    setRow('outputs', output.key, {
                                        expiredDate: event.target.value,
                                    })
                                }
                            />
                        </RecordFormField>
                        {actual && (
                            <NumberField
                                id="output-qty"
                                label="Quantity made"
                                value={output.qty}
                                onChange={(qty) =>
                                    setRow('outputs', output.key, { qty })
                                }
                                error={errors['outputs.0.qty']}
                            />
                        )}
                    </section>
                ) : (
                    <RowsTable
                        label="Results"
                        noun="result"
                        rows={data.outputs}
                        errors={errors}
                        errorKey="outputs"
                        withExpiry
                        withWeightFactor={actual}
                        qtyLabel={actual ? 'Total qty' : null}
                        onChange={(key, changes) =>
                            setRow('outputs', key, changes)
                        }
                        onRemove={(key) => removeRow('outputs', key)}
                        onAdd={() =>
                            form.setData('outputs', [
                                ...data.outputs,
                                emptyRow(),
                            ])
                        }
                    />
                )}

                {takesMaterials(data) && (
                    <RowsTable
                        label="Materials"
                        noun="material"
                        rows={data.materials}
                        errors={errors}
                        errorKey="materials"
                        withExpiry={false}
                        withWeightFactor={false}
                        qtyLabel="Total qty"
                        onChange={(key, changes) =>
                            setRow('materials', key, changes)
                        }
                        onRemove={(key) => removeRow('materials', key)}
                        onAdd={() =>
                            form.setData('materials', [
                                ...data.materials,
                                emptyRow(),
                            ])
                        }
                    />
                )}
            </RecordForm>
        </>
    );
}

function RowsTable({
    label,
    noun,
    rows,
    errors,
    errorKey,
    withExpiry,
    withWeightFactor,
    qtyLabel,
    onChange,
    onRemove,
    onAdd,
}: {
    label: string;
    noun: string;
    rows: Row[];
    errors: Record<string, string | undefined>;
    errorKey: 'outputs' | 'materials';
    withExpiry: boolean;
    withWeightFactor: boolean;
    /** null when the variant takes no quantity per row. */
    qtyLabel: string | null;
    onChange: (key: number, changes: Partial<Row>) => void;
    onRemove: (key: number) => void;
    onAdd: () => void;
}) {
    return (
        <div className="grid gap-3">
            <Table aria-label={label}>
                <TableHeader>
                    <TableRow>
                        <TableHead>Product</TableHead>
                        {qtyLabel !== null && (
                            <TableHead className="w-36 text-right">
                                {qtyLabel}
                            </TableHead>
                        )}
                        {withWeightFactor && (
                            <TableHead className="w-36 text-right">
                                Weight factor
                            </TableHead>
                        )}
                        {withExpiry && (
                            <TableHead className="w-44">Expiry date</TableHead>
                        )}
                        <TableHead className="w-12">
                            <span className="sr-only">Actions</span>
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {rows.map((row, index) => {
                        const n = index + 1;
                        const error = (field: string) =>
                            errors[`${errorKey}.${index}.${field}`];

                        return (
                            <TableRow key={row.key}>
                                <TableCell className="align-top">
                                    <LookupCombobox
                                        id={`${noun}-${row.key}-product`}
                                        label={`Product, ${noun} ${n}`}
                                        kind="product-details"
                                        value={
                                            row.product.id === null
                                                ? null
                                                : String(row.product.id)
                                        }
                                        selectedLabel={row.product.label}
                                        onChange={(option) =>
                                            onChange(row.key, {
                                                product: fromOption(option),
                                            })
                                        }
                                        placeholder="Search products"
                                    />
                                    <InputError
                                        message={error('productDetailId')}
                                    />
                                </TableCell>
                                {qtyLabel !== null && (
                                    <TableCell className="align-top">
                                        <NumberField
                                            id={`${noun}-${row.key}-qty`}
                                            label={`${qtyLabel}, ${noun} ${n}`}
                                            srOnly
                                            value={row.qty}
                                            onChange={(qty) =>
                                                onChange(row.key, { qty })
                                            }
                                            error={error('qty')}
                                        />
                                    </TableCell>
                                )}
                                {withWeightFactor && (
                                    <TableCell className="align-top">
                                        <NumberField
                                            id={`${noun}-${row.key}-weight`}
                                            label={`Weight factor, ${noun} ${n}`}
                                            srOnly
                                            value={row.weightFactor}
                                            onChange={(weightFactor) =>
                                                onChange(row.key, {
                                                    weightFactor,
                                                })
                                            }
                                            error={error('weightFactor')}
                                        />
                                    </TableCell>
                                )}
                                {withExpiry && (
                                    <TableCell className="align-top">
                                        <Label
                                            htmlFor={`${noun}-${row.key}-expiry`}
                                            className="sr-only"
                                        >
                                            {`Expiry date, ${noun} ${n}`}
                                        </Label>
                                        <Input
                                            id={`${noun}-${row.key}-expiry`}
                                            type="date"
                                            value={row.expiredDate}
                                            onChange={(event) =>
                                                onChange(row.key, {
                                                    expiredDate:
                                                        event.target.value,
                                                })
                                            }
                                        />
                                        <InputError
                                            message={error('expiredDate')}
                                        />
                                    </TableCell>
                                )}
                                <TableCell className="align-top">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        aria-label={`Remove ${noun} ${n}`}
                                        disabled={rows.length <= 1}
                                        onClick={() => onRemove(row.key)}
                                    >
                                        <Trash2
                                            className="size-4"
                                            aria-hidden
                                        />
                                    </Button>
                                </TableCell>
                            </TableRow>
                        );
                    })}
                </TableBody>
            </Table>
            <InputError message={errors[errorKey]} />
            <div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={onAdd}
                >
                    <Plus className="size-4" aria-hidden />
                    {`Add ${noun}`}
                </Button>
            </div>
        </div>
    );
}
