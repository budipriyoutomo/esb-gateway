import { Head, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { ClosingAutoMapDialog } from '@/components/closing-auto-map-dialog';
import { ClosingMappingNav } from '@/components/closing-mapping-nav';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { FilterBar } from '@/components/filter-bar';
import InputError from '@/components/input-error';
import { ListPagination } from '@/components/list-pagination';
import { LookupCombobox } from '@/components/lookup-combobox';
import { PageHeader } from '@/components/page-header';
import { SelectFilterField } from '@/components/select-filter-field';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFilterForm } from '@/hooks/use-filter-form';
import { fetchLookup } from '@/lib/lookups';
import type { LookupOption } from '@/lib/lookups';
import { fromPaginator } from '@/lib/pagination';
import type { LaravelPaginator } from '@/lib/pagination';
import { items as itemsIndex } from '@/routes/closing-mappings';
import { destroy, update } from '@/routes/closing-mappings/items';
import { index as closingRecapsIndex } from '@/routes/closing-recaps';
import type { ClosingItemMapping, ClosingItemSource } from '@/types/closing';
import { SOURCE_LABELS } from '@/types/closing';

type ItemRow = {
    source: ClosingItemSource;
    key: string;
    code: string | null;
    name: string | null;
    recaps: number;
    needsBom: boolean;
    mapping: ClosingItemMapping | null;
};

type Props = {
    canManage: boolean;
    filters: Record<string, string>;
    items: LaravelPaginator<ItemRow>;
};

type BomHint =
    | { kind: 'none' }
    | { kind: 'searching'; name: string }
    | { kind: 'not-found'; name: string }
    | null;

/**
 * The single ERP bill of material whose name is exactly this one, case and
 * surrounding spaces ignored (ADR-043); null when none or several are.
 */
async function findBomByName(
    name: string,
): Promise<{ id: number; name: string } | null> {
    const key = name.trim().toUpperCase();

    try {
        const page = await fetchLookup('bills-of-material', {
            search: name.trim(),
            page: 1,
            branchId: null,
            customerId: null,
        });
        const exact = page.options.filter(
            (option) => option.label.trim().toUpperCase() === key,
        );

        return exact.length === 1
            ? { id: Number(exact[0].value), name: exact[0].label }
            : null;
    } catch {
        return null;
    }
}

function menuLabel(mapping: ClosingItemMapping | null): string | null {
    if (mapping?.esbMenuId == null) return null;

    return mapping.esbMenuCode
        ? `${mapping.esbMenuCode} · ${mapping.esbMenuName}`
        : mapping.esbMenuName;
}

export default function ClosingItemMappings({
    canManage,
    filters,
    items,
}: Props) {
    const [editing, setEditing] = useState<ItemRow | null>(null);
    const [autoMapping, setAutoMapping] = useState(false);
    const form = useFilterForm(itemsIndex().url, filters, [
        { key: 'search', chip: (value) => `“${value}”` },
        {
            key: 'source',
            chip: (value) => SOURCE_LABELS[value as ClosingItemSource] ?? value,
        },
        { key: 'unmapped', chip: () => 'Not mapped only' },
        {
            key: 'bom',
            chip: (value) => (value === 'with' ? 'With BOM' : 'Without BOM'),
        },
        {
            key: 'menu',
            chip: (value) =>
                value === 'with' ? 'With ERP menu' : 'Without ERP menu',
        },
        { key: 'esbMenu', chip: (value) => `ERP menu “${value}”` },
    ]);

    const columns: DataTableColumn<ItemRow>[] = [
        {
            key: 'item',
            header: 'Item',
            cell: (row) => (
                <div className="grid">
                    <span className="font-medium">
                        {row.name ?? row.code ?? row.key}
                    </span>
                    <span className="text-muted-foreground text-xs">
                        {SOURCE_LABELS[row.source]}
                        {row.code ? ` · ${row.code}` : ''}
                    </span>
                </div>
            ),
        },
        {
            key: 'menu',
            header: 'ERP menu (sales)',
            cell: (row) =>
                menuLabel(row.mapping) ?? (
                    <Badge variant="destructive">Not mapped</Badge>
                ),
        },
        {
            key: 'bom',
            header: 'Bill of material (item journals)',
            cell: (row) => {
                if (!row.needsBom) return 'Not used';

                return (
                    row.mapping?.bomName ?? (
                        <Badge variant="destructive">Not mapped</Badge>
                    )
                );
            },
        },
        {
            key: 'recaps',
            header: 'Recaps',
            align: 'right',
            cell: (row) => row.recaps,
        },
    ];

    if (canManage) {
        columns.push({
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            label: 'Actions',
            align: 'right',
            cell: (row) => (
                <div className="flex justify-end gap-2">
                    <Button
                        size="sm"
                        variant="outline"
                        aria-label={`${row.mapping ? 'Edit' : 'Map'} ${row.name ?? row.key}`}
                        onClick={() => {
                            setEditing(row);
                        }}
                    >
                        {row.mapping ? 'Edit' : 'Map'}
                    </Button>
                    {row.mapping && (
                        <Button
                            size="sm"
                            variant="ghost"
                            aria-label={`Remove ${row.name ?? row.key}`}
                            onClick={() => {
                                if (
                                    window.confirm(
                                        `Remove the mapping of ${row.name ?? row.key}?`,
                                    )
                                ) {
                                    router.delete(
                                        destroy({
                                            source: row.source,
                                            key: row.key,
                                        }).url,
                                        { preserveScroll: true },
                                    );
                                }
                            }}
                        >
                            Remove
                        </Button>
                    )}
                </div>
            ),
        });
    }

    return (
        <>
            <Head title="Closing mappings · Menus & products" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="Closing mappings"
                    description="Each closing menu's ERP menu and bill of material, and each POS product's ERP menu. Items appear here once a recap has carried them."
                    back={{
                        href: closingRecapsIndex(),
                        label: 'Closing recaps',
                    }}
                    actions={
                        canManage ? (
                            <Button
                                variant="outline"
                                onClick={() => {
                                    setAutoMapping(true);
                                }}
                            >
                                Auto-map by code
                            </Button>
                        ) : undefined
                    }
                />

                <ClosingMappingNav current="items" />

                <FilterBar
                    id="closing-items"
                    search={{
                        label: 'Name or code',
                        value: form.values.search!,
                        onChange: (value) => form.set('search', value),
                        placeholder: 'Name or code',
                    }}
                    {...form.bar}
                    defaultAdvancedOpen={Boolean(
                        filters.source ||
                        filters.unmapped ||
                        filters.bom ||
                        filters.menu ||
                        filters.esbMenu,
                    )}
                >
                    <SelectFilterField
                        id="closing-items-source"
                        label="Source"
                        anyLabel="Any source"
                        options={(['closing', 'pos_only'] as const).map(
                            (source) => ({
                                value: source,
                                label: SOURCE_LABELS[source],
                            }),
                        )}
                        value={form.values.source ?? ''}
                        onChange={(source) => {
                            form.set('source', source);
                            form.apply({ ...form.values, source });
                        }}
                    />
                    {/* "Without BOM" lists closing menus only: a POS
                        product never takes one. */}
                    <SelectFilterField
                        id="closing-items-bom"
                        label="BOM"
                        anyLabel="Any BOM"
                        options={[
                            { value: 'with', label: 'With BOM' },
                            { value: 'without', label: 'Without BOM' },
                        ]}
                        value={form.values.bom ?? ''}
                        onChange={(bom) => {
                            form.set('bom', bom);
                            form.apply({ ...form.values, bom });
                        }}
                    />
                    <SelectFilterField
                        id="closing-items-menu"
                        label="ERP menu"
                        anyLabel="Any ERP menu"
                        options={[
                            { value: 'with', label: 'With ERP menu' },
                            { value: 'without', label: 'Without ERP menu' },
                        ]}
                        value={form.values.menu ?? ''}
                        onChange={(menu) => {
                            form.set('menu', menu);
                            form.apply({ ...form.values, menu });
                        }}
                    />
                    <div className="grid w-full gap-1.5 sm:w-52">
                        <Label htmlFor="closing-items-esb-menu">
                            ERP menu code or name
                        </Label>
                        <Input
                            id="closing-items-esb-menu"
                            value={form.values.esbMenu ?? ''}
                            onChange={(event) => {
                                form.set('esbMenu', event.target.value);
                            }}
                        />
                    </div>
                    <div className="flex items-center gap-2 self-end pb-2">
                        <Checkbox
                            id="closing-items-unmapped"
                            checked={filters.unmapped === '1'}
                            onCheckedChange={(checked) => {
                                const unmapped = checked === true ? '1' : '';
                                form.set('unmapped', unmapped);
                                form.apply({ ...form.values, unmapped });
                            }}
                        />
                        <Label htmlFor="closing-items-unmapped">
                            Not mapped only
                        </Label>
                    </div>
                </FilterBar>

                <DataTable
                    caption="Menu and product mappings"
                    columns={columns}
                    rows={items.data}
                    rowKey={(row) => `${row.source}:${row.key}`}
                    empty="No item matched these filters."
                />

                <ListPagination
                    pagination={fromPaginator(items)}
                    noun="items"
                    onPageChange={form.goToPage}
                />
            </div>

            {autoMapping && (
                <ClosingAutoMapDialog
                    onClose={() => {
                        setAutoMapping(false);
                    }}
                />
            )}

            {editing && (
                <ItemDialog
                    row={editing}
                    onClose={() => {
                        setEditing(null);
                    }}
                />
            )}
        </>
    );
}

function ItemDialog({ row, onClose }: { row: ItemRow; onClose: () => void }) {
    const form = useForm({
        esbMenuId: row.mapping?.esbMenuId ?? null,
        esbMenuCode: row.mapping?.esbMenuCode ?? '',
        esbMenuName: row.mapping?.esbMenuName ?? '',
        bomId: row.mapping?.bomId ?? null,
        bomName: row.mapping?.bomName ?? '',
    });
    const [bomHint, setBomHint] = useState<BomHint>(null);
    const menuPick = useRef(0);

    function setBom(bom: { id: number; name: string } | null) {
        form.setData((data) => ({
            ...data,
            bomId: bom?.id ?? null,
            bomName: bom?.name ?? '',
        }));
    }

    /**
     * ADR-040: a closing menu's BOM is the one set on the ESB menu. ADR-043:
     * when the ESB names it without an ID, the Core BOM with exactly that
     * name is taken; none there, none here, and the operator picks.
     */
    async function takeMenuBom(option: LookupOption | null) {
        const pick = ++menuPick.current;

        if (!row.needsBom || option === null) {
            setBomHint(null);

            return;
        }

        const id = option.meta.bomId;
        const name = String(option.meta.bomName ?? '').trim();

        if (id != null) {
            setBom({ id: Number(id), name });
            setBomHint(null);

            return;
        }

        setBom(null);

        if (name === '') {
            setBomHint({ kind: 'none' });

            return;
        }

        setBomHint({ kind: 'searching', name });
        const found = await findBomByName(name);

        // Another menu was picked meanwhile: its answer wins.
        if (pick !== menuPick.current) return;

        setBom(found);
        setBomHint(found ? null : { kind: 'not-found', name });
    }

    function submit(event: FormEvent) {
        event.preventDefault();
        form.transform((data) =>
            row.needsBom ? data : { ...data, bomId: null, bomName: '' },
        );
        form.put(update({ source: row.source, key: row.key }).url, {
            preserveScroll: true,
            onSuccess: onClose,
        });
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
        >
            <DialogContent>
                <form onSubmit={submit} noValidate>
                    <DialogHeader>
                        <DialogTitle>Map {row.name ?? row.key}</DialogTitle>
                        <DialogDescription>
                            {row.needsBom
                                ? "The ERP menu receives its sales. Its waste, adjustment and compensation are expanded through the bill of material, one level deep. The bill of material is the ESB menu's own, and can be changed here."
                                : 'The ERP menu receives its sales. A POS product has no item journal.'}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-4 py-4">
                        <div className="grid gap-2">
                            <LookupCombobox
                                id="item-menu"
                                label="ERP menu"
                                kind="pos-menus"
                                value={
                                    form.data.esbMenuId === null
                                        ? null
                                        : String(form.data.esbMenuId)
                                }
                                selectedLabel={
                                    form.data.esbMenuName === ''
                                        ? null
                                        : form.data.esbMenuName
                                }
                                onChange={(option) => {
                                    form.setData((data) => ({
                                        ...data,
                                        esbMenuId: option
                                            ? Number(option.value)
                                            : null,
                                        esbMenuCode: option?.code ?? '',
                                        esbMenuName: option?.label ?? '',
                                    }));
                                    void takeMenuBom(option);
                                }}
                            />
                            <InputError
                                message={
                                    form.errors.esbMenuId ??
                                    form.errors.esbMenuCode ??
                                    form.errors.esbMenuName
                                }
                            />
                        </div>

                        {row.needsBom && (
                            <div className="grid gap-2">
                                <LookupCombobox
                                    id="item-bom"
                                    label="Bill of material"
                                    kind="bills-of-material"
                                    value={
                                        form.data.bomId === null
                                            ? null
                                            : String(form.data.bomId)
                                    }
                                    selectedLabel={
                                        form.data.bomName === ''
                                            ? null
                                            : form.data.bomName
                                    }
                                    onChange={(option) => {
                                        // A hand pick ends any search in flight.
                                        menuPick.current++;
                                        setBomHint(null);
                                        setBom(
                                            option
                                                ? {
                                                      id: Number(option.value),
                                                      name: option.label,
                                                  }
                                                : null,
                                        );
                                    }}
                                />
                                {bomHint && form.data.bomId === null && (
                                    <p
                                        role="status"
                                        className="text-muted-foreground text-sm"
                                    >
                                        {bomHint.kind === 'none' &&
                                            'This ESB menu has no bill of material: pick one.'}
                                        {bomHint.kind === 'searching' &&
                                            `Looking for “${bomHint.name}” in the ERP…`}
                                        {bomHint.kind === 'not-found' &&
                                            `The ESB menu's bill of material “${bomHint.name}” is not a single ERP bill of material by that name: pick one.`}
                                    </p>
                                )}
                                <InputError
                                    message={
                                        form.errors.bomId ?? form.errors.bomName
                                    }
                                />
                            </div>
                        )}
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            Save
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
