import { Head, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import type { ReactNode } from 'react';
import InputError from '@/components/input-error';
import { LookupCombobox } from '@/components/lookup-combobox';
import { RecordForm, RecordFormField } from '@/components/record-form';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
    index as customersIndex,
    show as customerShow,
    store as storeRoute,
    update as updateRoute,
} from '@/routes/customers';
import type {
    Customer,
    CustomerAddressField,
    CustomerTaxAddress,
    GreetingOption,
} from '@/types/master-data';

type Keyed<T> = T & { key: number };

type Pic = Keyed<{
    id: number | null;
    greetingId: number | null;
    name: string;
    cellPhone: string;
    email: string;
    isDefault: boolean;
    sendSoEmail: boolean;
    active: boolean;
}>;

type Branch = Keyed<{ id: number | null; name: string; active: boolean }>;

type Bank = Keyed<{
    id: number | null;
    bankName: string;
    accountName: string;
    accountNumber: string;
    active: boolean;
}>;

type TaxField = Exclude<keyof CustomerTaxAddress, 'referMain'>;

type TextField =
    | 'name'
    | 'code'
    | 'receivableCoaNo'
    | 'npwp'
    | 'taxName'
    | 'phone1'
    | 'phone2'
    | 'fax'
    | 'notes'
    | CustomerAddressField;

type FormData = Record<TextField, string> & {
    categoryId: number | null;
    paymentId: number;
    paymentDueDays: string;
    salesRepId: number | null;
    vatSubject: boolean;
    lockVat: boolean;
    taxAddress: Record<TaxField, string> & { referMain: boolean };
    pics: Pic[];
    branches: Branch[];
    banks: Bank[];
};

const ADDRESS_FIELDS: { field: CustomerAddressField; label: string }[] = [
    { field: 'address', label: 'Address' },
    { field: 'block', label: 'Block' },
    { field: 'number', label: 'Number' },
    { field: 'rt', label: 'RT' },
    { field: 'rw', label: 'RW' },
    { field: 'subDistrict', label: 'Sub-district' },
    { field: 'district', label: 'District' },
    { field: 'city', label: 'City' },
    { field: 'state', label: 'Province' },
    { field: 'country', label: 'Country' },
    { field: 'zipCode', label: 'Zip code' },
];

const TAX_FIELDS: { field: TaxField; label: string }[] = [
    { field: 'address', label: 'Tax address' },
    { field: 'block', label: 'Tax block' },
    { field: 'number', label: 'Tax number' },
    { field: 'rt', label: 'Tax RT' },
    { field: 'rw', label: 'Tax RW' },
    { field: 'subDistrict', label: 'Tax sub-district' },
    { field: 'district', label: 'Tax district' },
    { field: 'city', label: 'Tax city' },
    { field: 'state', label: 'Tax province' },
    { field: 'country', label: 'Tax country' },
    { field: 'zipCode', label: 'Tax zip code' },
    { field: 'phone', label: 'Tax phone' },
];

let nextKey = 0;

function key(): number {
    nextKey += 1;

    return nextKey;
}

function text(value: string | null): string {
    return value ?? '';
}

function orNull(value: string): string | null {
    return value.trim() === '' ? null : value.trim();
}

function emptyPic(isDefault: boolean, greetingId: number | null): Pic {
    return {
        key: key(),
        id: null,
        greetingId,
        name: '',
        cellPhone: '',
        email: '',
        isDefault,
        sendSoEmail: false,
        active: true,
    };
}

function initial(
    customer: Customer | null,
    greetings: GreetingOption[],
): FormData {
    const firstGreeting = greetings[0]?.value ?? null;
    const address = Object.fromEntries(
        ADDRESS_FIELDS.map(({ field }) => [
            field,
            text(customer?.[field] ?? null),
        ]),
    ) as Record<CustomerAddressField, string>;
    const tax = Object.fromEntries(
        TAX_FIELDS.map(({ field }) => [
            field,
            text(customer?.taxAddress[field] ?? null),
        ]),
    ) as Record<TaxField, string>;

    return {
        name: customer?.name ?? '',
        code: text(customer?.code ?? null),
        categoryId: customer?.categoryId ?? null,
        paymentId: customer?.paymentId ?? 1,
        paymentDueDays:
            customer?.paymentDueDays === null ||
            customer?.paymentDueDays === undefined
                ? ''
                : String(customer.paymentDueDays),
        salesRepId: customer?.salesRepId ?? null,
        receivableCoaNo: text(customer?.receivableCoaNo ?? null),
        vatSubject: customer?.vatSubject ?? false,
        lockVat: customer?.lockVat ?? false,
        npwp: text(customer?.npwp ?? null),
        taxName: text(customer?.taxName ?? null),
        ...address,
        phone1: text(customer?.phone1 ?? null),
        phone2: text(customer?.phone2 ?? null),
        fax: text(customer?.fax ?? null),
        notes: text(customer?.notes ?? null),
        taxAddress: {
            referMain: customer?.taxAddress.referMain ?? true,
            ...tax,
        },
        pics:
            customer === null || customer.pics.length === 0
                ? [emptyPic(true, firstGreeting)]
                : customer.pics.map((pic) => ({
                      key: key(),
                      id: pic.id,
                      greetingId: pic.greetingId,
                      name: pic.name,
                      cellPhone: text(pic.cellPhone),
                      email: text(pic.email),
                      isDefault: pic.isDefault,
                      sendSoEmail: pic.sendSoEmail,
                      active: pic.active,
                  })),
        branches: (customer?.branches ?? []).map((branch) => ({
            key: key(),
            ...branch,
        })),
        banks: (customer?.banks ?? []).map((bank) => ({
            key: key(),
            id: bank.id,
            bankName: text(bank.bankName),
            accountName: text(bank.accountName),
            accountNumber: text(bank.accountNumber),
            active: bank.active,
        })),
    };
}

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section aria-label={title} className="grid gap-4">
            <h2 className="text-sm font-medium">{title}</h2>
            {children}
        </section>
    );
}

function CheckField({
    id,
    label,
    checked,
    onChange,
}: {
    id: string;
    label: string;
    checked: boolean;
    onChange: (checked: boolean) => void;
}) {
    return (
        <div className="flex items-center gap-2">
            <Checkbox
                id={id}
                checked={checked}
                onCheckedChange={(value) => onChange(value === true)}
            />
            <Label htmlFor={id}>{label}</Label>
        </div>
    );
}

const SELECT_CLASS =
    'border-input bg-background h-9 w-full rounded-md border px-2 text-sm';

/**
 * Create or change a customer ([ESB-074]). The ERP's update replaces the
 * contacts, branches and bank accounts, so every row is sent back with its
 * id; a saved row that is removed here is removed in the ERP.
 */
export default function CustomerForm({
    customer,
    greetings,
}: {
    customer: Customer | null;
    greetings: GreetingOption[];
}) {
    const form = useForm<FormData>(initial(customer, greetings));
    const errors = form.errors as Record<string, string | undefined>;
    const title = customer
        ? `Edit ${customer.name || 'customer'}`
        : 'New customer';

    function setRow<K extends 'pics' | 'branches' | 'banks'>(
        list: K,
        rowKey: number,
        changes: Partial<FormData[K][number]>,
    ) {
        const rows = (form.data[list] as FormData[K][number][]).map((row) =>
            row.key === rowKey ? { ...row, ...changes } : row,
        );

        form.setData(list, rows as never);
    }

    function removeRow(list: 'pics' | 'branches' | 'banks', rowKey: number) {
        const rows = (form.data[list] as { key: number }[]).filter(
            (row) => row.key !== rowKey,
        );

        form.setData(list, rows as never);
    }

    function makeDefault(rowKey: number) {
        form.setData(
            'pics',
            form.data.pics.map((pic) => ({
                ...pic,
                isDefault: pic.key === rowKey,
            })),
        );
    }

    function submit() {
        form.transform((data) => ({
            ...data,
            paymentDueDays:
                data.paymentDueDays.trim() === ''
                    ? null
                    : Number(data.paymentDueDays),
            pics: data.pics.map(({ key: _key, ...pic }) => ({
                ...pic,
                cellPhone: orNull(pic.cellPhone),
                email: orNull(pic.email),
            })),
            branches: data.branches.map(({ key: _key, ...branch }) => branch),
            banks: data.banks.map(({ key: _key, ...bank }) => ({
                ...bank,
                bankName: orNull(bank.bankName),
                accountName: orNull(bank.accountName),
                accountNumber: orNull(bank.accountNumber),
            })),
        }));

        if (customer) {
            form.put(updateRoute(customer.id).url);
        } else {
            form.post(storeRoute().url);
        }
    }

    function textField(field: TextField, label: string, maxLength: number) {
        return (
            <RecordFormField
                key={field}
                id={field}
                label={label}
                error={errors[field]}
            >
                <Input
                    id={field}
                    value={form.data[field]}
                    maxLength={maxLength}
                    onChange={(event) =>
                        form.setData(field, event.target.value)
                    }
                />
            </RecordFormField>
        );
    }

    return (
        <>
            <Head title={title} />

            <RecordForm
                title={title}
                description="Changes apply in the ERP as soon as they are saved."
                back={
                    customer
                        ? {
                              href: customerShow(customer.id),
                              label: customer.name || 'Customer',
                          }
                        : { href: customersIndex(), label: 'Customers' }
                }
                cancelHref={
                    customer ? customerShow(customer.id) : customersIndex()
                }
                submitLabel={customer ? 'Save changes' : 'Create customer'}
                onSubmit={submit}
                processing={form.processing}
                isDirty={form.isDirty}
                formError={errors.form}
            >
                <Section title="Customer">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <RecordFormField
                            id="name"
                            label="Name"
                            hint="Must be unique in the ERP."
                            error={errors.name}
                        >
                            <Input
                                id="name"
                                required
                                maxLength={50}
                                value={form.data.name}
                                onChange={(event) =>
                                    form.setData('name', event.target.value)
                                }
                            />
                        </RecordFormField>
                        {textField('code', 'Code', 20)}
                        <div className="grid gap-2">
                            <LookupCombobox
                                id="categoryId"
                                label="Category"
                                kind="customer-categories"
                                value={
                                    form.data.categoryId === null
                                        ? null
                                        : String(form.data.categoryId)
                                }
                                selectedLabel={
                                    form.data.categoryId === null
                                        ? null
                                        : `Category #${form.data.categoryId}`
                                }
                                onChange={(option) =>
                                    form.setData(
                                        'categoryId',
                                        option ? Number(option.value) : null,
                                    )
                                }
                                placeholder="No category"
                            />
                            <InputError message={errors.categoryId} />
                        </div>
                        <div className="grid gap-2">
                            <LookupCombobox
                                id="salesRepId"
                                label="Sales representative"
                                kind="sales-representatives"
                                value={
                                    form.data.salesRepId === null
                                        ? null
                                        : String(form.data.salesRepId)
                                }
                                selectedLabel={
                                    form.data.salesRepId === null
                                        ? null
                                        : `Sales rep #${form.data.salesRepId}`
                                }
                                onChange={(option) =>
                                    form.setData(
                                        'salesRepId',
                                        option ? Number(option.value) : null,
                                    )
                                }
                                placeholder="None"
                            />
                            <InputError message={errors.salesRepId} />
                        </div>
                    </div>
                </Section>

                <Section title="Payment and tax">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <RecordFormField
                            id="paymentId"
                            label="Payment"
                            error={errors.paymentId}
                        >
                            <select
                                id="paymentId"
                                className={SELECT_CLASS}
                                value={form.data.paymentId}
                                onChange={(event) =>
                                    form.setData(
                                        'paymentId',
                                        Number(event.target.value),
                                    )
                                }
                            >
                                <option value={1}>Cash</option>
                                <option value={2}>Credit</option>
                            </select>
                        </RecordFormField>
                        <RecordFormField
                            id="paymentDueDays"
                            label="Payment due (days)"
                            error={errors.paymentDueDays}
                        >
                            <Input
                                id="paymentDueDays"
                                type="number"
                                min={1}
                                max={999}
                                value={form.data.paymentDueDays}
                                onChange={(event) =>
                                    form.setData(
                                        'paymentDueDays',
                                        event.target.value,
                                    )
                                }
                            />
                        </RecordFormField>
                        {textField(
                            'receivableCoaNo',
                            'Receivable account number',
                            20,
                        )}
                        {textField('npwp', 'NPWP', 50)}
                        {textField('taxName', 'Tax name', 50)}
                        <div className="grid content-end gap-3">
                            <CheckField
                                id="vatSubject"
                                label="Subject to VAT"
                                checked={form.data.vatSubject}
                                onChange={(checked) =>
                                    form.setData('vatSubject', checked)
                                }
                            />
                            <CheckField
                                id="lockVat"
                                label="VAT locked"
                                checked={form.data.lockVat}
                                onChange={(checked) =>
                                    form.setData('lockVat', checked)
                                }
                            />
                        </div>
                    </div>
                </Section>

                <Section title="Address">
                    <div className="grid gap-4 sm:grid-cols-3">
                        {ADDRESS_FIELDS.map(({ field, label }) =>
                            textField(
                                field,
                                label,
                                field === 'address' ? 200 : 50,
                            ),
                        )}
                        {textField('phone1', 'Phone', 20)}
                        {textField('phone2', 'Phone 2', 20)}
                        {textField('fax', 'Fax', 20)}
                    </div>
                    {textField('notes', 'Notes', 200)}
                </Section>

                <Section title="Tax address">
                    <CheckField
                        id="taxReferMain"
                        label="Same as the address"
                        checked={form.data.taxAddress.referMain}
                        onChange={(checked) =>
                            form.setData('taxAddress', {
                                ...form.data.taxAddress,
                                referMain: checked,
                            })
                        }
                    />
                    {!form.data.taxAddress.referMain && (
                        <div className="grid gap-4 sm:grid-cols-3">
                            {TAX_FIELDS.map(({ field, label }) => (
                                <RecordFormField
                                    key={field}
                                    id={`tax-${field}`}
                                    label={label}
                                    error={errors[`taxAddress.${field}`]}
                                >
                                    <Input
                                        id={`tax-${field}`}
                                        value={form.data.taxAddress[field]}
                                        onChange={(event) =>
                                            form.setData('taxAddress', {
                                                ...form.data.taxAddress,
                                                [field]: event.target.value,
                                            })
                                        }
                                    />
                                </RecordFormField>
                            ))}
                        </div>
                    )}
                </Section>

                <Section title="Contacts">
                    {greetings.length === 0 && (
                        <Alert variant="destructive">
                            <AlertDescription>
                                No contact greetings are configured. Set
                                ESB_CUSTOMER_GREETINGS (for example
                                &quot;1:Bapak,2:Ibu&quot;) before saving a
                                customer.
                            </AlertDescription>
                        </Alert>
                    )}
                    <InputError message={errors.pics} />
                    <Table aria-label="Contacts">
                        <TableHeader>
                            <TableRow>
                                <TableHead className="w-32">Greeting</TableHead>
                                <TableHead>Name</TableHead>
                                <TableHead>Cell phone</TableHead>
                                <TableHead>Email</TableHead>
                                <TableHead>Default</TableHead>
                                <TableHead>SO email</TableHead>
                                <TableHead>Active</TableHead>
                                <TableHead className="w-12">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {form.data.pics.map((pic, index) => {
                                const row = index + 1;

                                return (
                                    <TableRow key={pic.key}>
                                        <TableCell className="align-top">
                                            <select
                                                aria-label={`Greeting, row ${row}`}
                                                className={SELECT_CLASS}
                                                value={pic.greetingId ?? ''}
                                                onChange={(event) =>
                                                    setRow('pics', pic.key, {
                                                        greetingId:
                                                            event.target
                                                                .value === ''
                                                                ? null
                                                                : Number(
                                                                      event
                                                                          .target
                                                                          .value,
                                                                  ),
                                                    })
                                                }
                                            >
                                                <option value="">—</option>
                                                {greetings.map((option) => (
                                                    <option
                                                        key={option.value}
                                                        value={option.value}
                                                    >
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </select>
                                            <InputError
                                                message={
                                                    errors[
                                                        `pics.${index}.greetingId`
                                                    ]
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="align-top">
                                            <Input
                                                aria-label={`Contact name, row ${row}`}
                                                maxLength={50}
                                                value={pic.name}
                                                onChange={(event) =>
                                                    setRow('pics', pic.key, {
                                                        name: event.target
                                                            .value,
                                                    })
                                                }
                                            />
                                            <InputError
                                                message={
                                                    errors[`pics.${index}.name`]
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="align-top">
                                            <Input
                                                aria-label={`Cell phone, row ${row}`}
                                                maxLength={20}
                                                value={pic.cellPhone}
                                                onChange={(event) =>
                                                    setRow('pics', pic.key, {
                                                        cellPhone:
                                                            event.target.value,
                                                    })
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="align-top">
                                            <Input
                                                aria-label={`Email, row ${row}`}
                                                // Not type="email": the ERP's own no-email
                                                // value "_@_._" must pass; the server checks it.
                                                type="text"
                                                inputMode="email"
                                                maxLength={50}
                                                value={pic.email}
                                                onChange={(event) =>
                                                    setRow('pics', pic.key, {
                                                        email: event.target
                                                            .value,
                                                    })
                                                }
                                            />
                                            <InputError
                                                message={
                                                    errors[
                                                        `pics.${index}.email`
                                                    ]
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="align-top">
                                            <input
                                                type="radio"
                                                name="default-contact"
                                                aria-label={`Default contact, row ${row}`}
                                                checked={pic.isDefault}
                                                onChange={() =>
                                                    makeDefault(pic.key)
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="align-top">
                                            <Checkbox
                                                aria-label={`Receives SO email, row ${row}`}
                                                checked={pic.sendSoEmail}
                                                onCheckedChange={(value) =>
                                                    setRow('pics', pic.key, {
                                                        sendSoEmail:
                                                            value === true,
                                                    })
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="align-top">
                                            <Checkbox
                                                aria-label={`Contact active, row ${row}`}
                                                checked={pic.active}
                                                onCheckedChange={(value) =>
                                                    setRow('pics', pic.key, {
                                                        active: value === true,
                                                    })
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="align-top">
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                aria-label={`Remove contact ${row}`}
                                                disabled={
                                                    form.data.pics.length === 1
                                                }
                                                onClick={() =>
                                                    removeRow('pics', pic.key)
                                                }
                                            >
                                                <Trash2 />
                                            </Button>
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                    <div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                form.setData('pics', [
                                    ...form.data.pics,
                                    emptyPic(
                                        false,
                                        greetings[0]?.value ?? null,
                                    ),
                                ])
                            }
                        >
                            <Plus /> Add contact
                        </Button>
                    </div>
                </Section>

                <Section title="Branches">
                    <p className="text-muted-foreground text-sm">
                        The customer&apos;s own branches (delivery points).
                        Removing a saved one removes it in the ERP; untick
                        Active to keep it but stop using it.
                    </p>
                    <Table aria-label="Branches">
                        <TableHeader>
                            <TableRow>
                                <TableHead>Branch name</TableHead>
                                <TableHead>Active</TableHead>
                                <TableHead className="w-12">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {form.data.branches.map((branch, index) => (
                                <TableRow key={branch.key}>
                                    <TableCell>
                                        <Input
                                            aria-label={`Branch name, row ${index + 1}`}
                                            maxLength={50}
                                            value={branch.name}
                                            onChange={(event) =>
                                                setRow('branches', branch.key, {
                                                    name: event.target.value,
                                                })
                                            }
                                        />
                                        <InputError
                                            message={
                                                errors[`branches.${index}.name`]
                                            }
                                        />
                                    </TableCell>
                                    <TableCell>
                                        <Checkbox
                                            aria-label={`Branch active, row ${index + 1}`}
                                            checked={branch.active}
                                            onCheckedChange={(value) =>
                                                setRow('branches', branch.key, {
                                                    active: value === true,
                                                })
                                            }
                                        />
                                    </TableCell>
                                    <TableCell>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            aria-label={`Remove branch ${index + 1}`}
                                            onClick={() =>
                                                removeRow(
                                                    'branches',
                                                    branch.key,
                                                )
                                            }
                                        >
                                            <Trash2 />
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                    <div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                form.setData('branches', [
                                    ...form.data.branches,
                                    {
                                        key: key(),
                                        id: null,
                                        name: '',
                                        active: true,
                                    },
                                ])
                            }
                        >
                            <Plus /> Add branch
                        </Button>
                    </div>
                </Section>

                <Section title="Bank accounts">
                    <Table aria-label="Bank accounts">
                        <TableHeader>
                            <TableRow>
                                <TableHead>Bank</TableHead>
                                <TableHead>Account holder</TableHead>
                                <TableHead>Account number</TableHead>
                                <TableHead>Active</TableHead>
                                <TableHead className="w-12">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {form.data.banks.map((bank, index) => (
                                <TableRow key={bank.key}>
                                    {(
                                        [
                                            ['bankName', 'Bank'],
                                            ['accountName', 'Account holder'],
                                            ['accountNumber', 'Account number'],
                                        ] as const
                                    ).map(([field, label]) => (
                                        <TableCell key={field}>
                                            <Input
                                                aria-label={`${label}, row ${index + 1}`}
                                                maxLength={200}
                                                value={bank[field]}
                                                onChange={(event) =>
                                                    setRow('banks', bank.key, {
                                                        [field]:
                                                            event.target.value,
                                                    })
                                                }
                                            />
                                        </TableCell>
                                    ))}
                                    <TableCell>
                                        <Checkbox
                                            aria-label={`Bank account active, row ${index + 1}`}
                                            checked={bank.active}
                                            onCheckedChange={(value) =>
                                                setRow('banks', bank.key, {
                                                    active: value === true,
                                                })
                                            }
                                        />
                                    </TableCell>
                                    <TableCell>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            aria-label={`Remove bank account ${index + 1}`}
                                            onClick={() =>
                                                removeRow('banks', bank.key)
                                            }
                                        >
                                            <Trash2 />
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                    <div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                form.setData('banks', [
                                    ...form.data.banks,
                                    {
                                        key: key(),
                                        id: null,
                                        bankName: '',
                                        accountName: '',
                                        accountNumber: '',
                                        active: true,
                                    },
                                ])
                            }
                        >
                            <Plus /> Add bank account
                        </Button>
                    </div>
                </Section>
            </RecordForm>
        </>
    );
}
