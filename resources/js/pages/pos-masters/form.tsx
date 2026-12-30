import { Head, useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { LookupCombobox } from '@/components/lookup-combobox';
import { RecordForm, RecordFormField } from '@/components/record-form';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index as indexRoute, store } from '@/routes/pos-masters';
import type { PosMenuCategoryOption, PosMenuItem } from '@/types/pos-master';

type Props = {
    item: PosMenuItem;
    categories: PosMenuCategoryOption[];
    templates: { id: number; name: string }[];
};

type Account = 'salesAccount' | 'cogsAccount' | 'discountAccount';

/** Mirrors StorePosMenuRequest. */
const CODE_MAX = 50;
const NAME_MAX = 100;
const SHORT_NAME_MAX = 50;
const ACCOUNT_MAX = 20;

const ACCOUNTS: { field: Account; label: string }[] = [
    { field: 'salesAccount', label: 'Sales account' },
    { field: 'cogsAccount', label: 'COGS account' },
    { field: 'discountAccount', label: 'Discount account' },
];

const SELECT_CLASS =
    'border-input bg-background h-9 w-full rounded-md border px-3 text-sm';

/**
 * Add one menu the POS sent to the ESB (ADR-045, [ESB-077]). The POS gives
 * the code, name and price; the category, accounts and taxes are the
 * person's to choose, and start empty.
 */
export default function PosMenuForm({ item, categories, templates }: Props) {
    const name = item.name ?? '';
    const form = useForm({
        code: item.code ?? '',
        name: name.slice(0, NAME_MAX),
        shortName: name.slice(0, SHORT_NAME_MAX),
        categoryDetailId: '',
        salesAccount: '',
        cogsAccount: '',
        discountAccount: '',
        tax: '',
        otherTax: '',
        bomId: null as number | null,
        bomName: '',
        /** Price per template id; "" leaves the menu off the template. */
        prices: {} as Record<number, string>,
    });
    const { data } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const priced = templates.filter(
        (template) => (data.prices[template.id] ?? '') !== '',
    );

    function chooseCategory(detailId: string) {
        const category = categories.find(
            (option) => String(option.detailId) === detailId,
        );

        // The accounts the ESB has on the category; still editable.
        form.setData((current) => ({
            ...current,
            categoryDetailId: detailId,
            salesAccount: category?.salesAccount ?? '',
            cogsAccount: category?.cogsAccount ?? '',
            discountAccount: category?.discountAccount ?? '',
        }));
    }

    function submit() {
        form.transform(({ prices, ...current }) => ({
            ...current,
            templates: priced.map((template) => ({
                id: template.id,
                price: Number(prices[template.id]),
            })),
        }));
        form.post(store({ source: item.source, key: item.key }).url);
    }

    return (
        <>
            <Head title={`Add ${name || item.key} to ESB`} />

            <RecordForm
                title={`Add ${name || item.key} to ESB`}
                description="Created in ESB OMS straight away, then mapped to this POS item."
                back={{ href: indexRoute(), label: 'POS masters' }}
                cancelHref={indexRoute()}
                submitLabel="Add to ESB"
                onSubmit={submit}
                processing={form.processing}
                isDirty={form.isDirty}
                formError={errors.form}
            >
                <div className="grid gap-4 sm:grid-cols-2">
                    <RecordFormField
                        id="code"
                        label="Menu code"
                        error={errors.code}
                    >
                        <Input
                            id="code"
                            required
                            maxLength={CODE_MAX}
                            value={data.code}
                            onChange={(event) =>
                                form.setData('code', event.target.value)
                            }
                        />
                    </RecordFormField>
                    <RecordFormField id="name" label="Name" error={errors.name}>
                        <Input
                            id="name"
                            required
                            maxLength={NAME_MAX}
                            value={data.name}
                            onChange={(event) =>
                                form.setData('name', event.target.value)
                            }
                        />
                    </RecordFormField>
                    <RecordFormField
                        id="shortName"
                        label="Short name (POS button)"
                        error={errors.shortName}
                    >
                        <Input
                            id="shortName"
                            required
                            maxLength={SHORT_NAME_MAX}
                            value={data.shortName}
                            onChange={(event) =>
                                form.setData('shortName', event.target.value)
                            }
                        />
                    </RecordFormField>
                    <RecordFormField
                        id="categoryDetailId"
                        label="Menu category"
                        error={errors.categoryDetailId}
                        hint="Fills the accounts below from the category."
                    >
                        <select
                            id="categoryDetailId"
                            required
                            className={SELECT_CLASS}
                            value={data.categoryDetailId}
                            onChange={(event) =>
                                chooseCategory(event.target.value)
                            }
                        >
                            <option value="">Choose a category</option>
                            {categories.map((option) => (
                                <option
                                    key={option.detailId}
                                    value={option.detailId}
                                >
                                    {option.label}
                                </option>
                            ))}
                        </select>
                    </RecordFormField>
                    {ACCOUNTS.map(({ field, label }) => (
                        <div key={field} className="grid content-start gap-2">
                            <LookupCombobox
                                id={field}
                                label={label}
                                kind="coa-accounts"
                                value={data[field] === '' ? null : data[field]}
                                selectedLabel={data[field] || null}
                                onChange={(option) =>
                                    // The ERP takes the account's description.
                                    form.setData(field, option?.label ?? '')
                                }
                                placeholder="Search accounts"
                            />
                            {data[field].length > ACCOUNT_MAX && (
                                <p className="text-muted-foreground text-xs">
                                    The ERP takes descriptions of at most{' '}
                                    {ACCOUNT_MAX} characters.
                                </p>
                            )}
                            <InputError message={errors[field]} />
                        </div>
                    ))}
                    <RecordFormField id="tax" label="Tax" error={errors.tax}>
                        <select
                            id="tax"
                            required
                            className={SELECT_CLASS}
                            value={data.tax}
                            onChange={(event) =>
                                form.setData('tax', event.target.value)
                            }
                        >
                            <option value="">Choose the tax</option>
                            <option value="0">No</option>
                            <option value="1">Yes, Tax</option>
                            <option value="2">Yes, VAT</option>
                        </select>
                    </RecordFormField>
                    <RecordFormField
                        id="otherTax"
                        label="Other tax (service charge)"
                        error={errors.otherTax}
                    >
                        <select
                            id="otherTax"
                            required
                            className={SELECT_CLASS}
                            value={data.otherTax}
                            onChange={(event) =>
                                form.setData('otherTax', event.target.value)
                            }
                        >
                            <option value="">Choose yes or no</option>
                            <option value="1">Yes</option>
                            <option value="0">No</option>
                        </select>
                    </RecordFormField>
                    {item.source === 'closing' && (
                        <div className="grid content-start gap-2">
                            <LookupCombobox
                                id="bomId"
                                label="Bill of material (optional)"
                                kind="bills-of-material"
                                value={
                                    data.bomId === null
                                        ? null
                                        : String(data.bomId)
                                }
                                selectedLabel={data.bomName || null}
                                onChange={(option) =>
                                    form.setData((current) => ({
                                        ...current,
                                        bomId: option
                                            ? Number(option.value)
                                            : null,
                                        bomName: option?.label ?? '',
                                    }))
                                }
                                placeholder="Search bills of material"
                            />
                            <InputError
                                message={errors.bomId ?? errors.bomName}
                            />
                        </div>
                    )}
                </div>

                <fieldset className="grid gap-3">
                    <legend className="mb-1 text-sm font-medium">
                        Price per menu template
                    </legend>
                    <p className="text-muted-foreground text-sm">
                        {item.prices.length > 0
                            ? `POS price in the newest recap: ${item.prices.join(', ')}. `
                            : 'No recap has carried a price for this item. '}
                        Leave a template empty to keep the menu off it.
                    </p>
                    {templates.length === 0 && (
                        <p className="text-muted-foreground text-sm">
                            The ESB&apos;s menus name no active template.
                        </p>
                    )}
                    {templates.map((template) => {
                        const index = priced.indexOf(template);

                        return (
                            <div
                                key={template.id}
                                className="grid items-center gap-2 sm:grid-cols-2"
                            >
                                <Label htmlFor={`template-${template.id}`}>
                                    {template.name}
                                </Label>
                                <div>
                                    <Input
                                        id={`template-${template.id}`}
                                        type="number"
                                        inputMode="decimal"
                                        min={0}
                                        step="0.0001"
                                        className="text-right"
                                        placeholder={
                                            item.prices.length === 1
                                                ? String(item.prices[0])
                                                : undefined
                                        }
                                        value={data.prices[template.id] ?? ''}
                                        onChange={(event) =>
                                            form.setData('prices', {
                                                ...data.prices,
                                                [template.id]:
                                                    event.target.value,
                                            })
                                        }
                                    />
                                    {index >= 0 && (
                                        <InputError
                                            message={
                                                errors[
                                                    `templates.${index}.price`
                                                ]
                                            }
                                        />
                                    )}
                                </div>
                            </div>
                        );
                    })}
                    <InputError message={errors.templates} />
                </fieldset>
            </RecordForm>
        </>
    );
}
