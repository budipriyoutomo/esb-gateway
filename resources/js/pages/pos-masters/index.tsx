import { Head, Link } from '@inertiajs/react';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { FilterBar } from '@/components/filter-bar';
import { ListPagination } from '@/components/list-pagination';
import { PageHeader } from '@/components/page-header';
import { SelectFilterField } from '@/components/select-filter-field';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useFilterForm } from '@/hooks/use-filter-form';
import { formatDateTime } from '@/lib/format';
import { fromPaginator } from '@/lib/pagination';
import type { LaravelPaginator } from '@/lib/pagination';
import { items as itemMappings, payments } from '@/routes/closing-mappings';
import { create, index as indexRoute } from '@/routes/pos-masters';
import { SOURCE_LABELS } from '@/types/closing';
import type { PosMenuRow, PosMenuState } from '@/types/pos-master';

type Props = {
    canAdd: boolean;
    filters: Record<string, string>;
    counts: Record<PosMenuState, number>;
    listInfo: { menusRead: number; readAt: string };
    items: LaravelPaginator<PosMenuRow>;
};

const STATE_LABELS: Record<PosMenuState, string> = {
    new: 'Not in ESB',
    'in-esb': 'In ESB, not mapped',
    ambiguous: 'Several ESB menus',
    mapped: 'Mapped',
};

const STATE_VARIANTS: Record<
    PosMenuState,
    'destructive' | 'outline' | 'secondary'
> = {
    new: 'destructive',
    'in-esb': 'outline',
    ambiguous: 'outline',
    mapped: 'secondary',
};

const STATES = Object.keys(STATE_LABELS) as PosMenuState[];

/**
 * The menus and products the POS sent in closing recaps, beside the ESB's
 * menus (ADR-045). One the ESB lacks can be added.
 */
export default function PosMastersIndex({
    canAdd,
    filters,
    counts,
    listInfo,
    items,
}: Props) {
    const form = useFilterForm(indexRoute().url, filters, [
        { key: 'search', chip: (value) => `“${value}”` },
        {
            key: 'state',
            chip: (value) => STATE_LABELS[value as PosMenuState] ?? value,
        },
    ]);

    const columns: DataTableColumn<PosMenuRow>[] = [
        {
            key: 'item',
            header: 'POS item',
            cell: (row) => (
                <div className="grid">
                    <span className="font-medium">
                        {row.name ?? row.code ?? row.key}
                    </span>
                    <span className="text-muted-foreground text-xs">
                        {SOURCE_LABELS[row.source]}
                        {row.code ? ` · ${row.code}` : ' · No code'}
                    </span>
                </div>
            ),
        },
        {
            key: 'state',
            header: 'Status',
            cell: (row) => (
                <Badge variant={STATE_VARIANTS[row.state]}>
                    {STATE_LABELS[row.state]}
                </Badge>
            ),
        },
        {
            key: 'menus',
            header: 'ESB menu',
            cell: (row) =>
                row.menus.length === 0
                    ? '—'
                    : row.menus
                          .map((menu) =>
                              menu.code
                                  ? `${menu.code} · ${menu.name}`
                                  : menu.name,
                          )
                          .join(', '),
        },
        {
            key: 'recaps',
            header: 'Recaps',
            align: 'right',
            cell: (row) => row.recaps,
        },
    ];

    if (canAdd) {
        columns.push({
            key: 'actions',
            header: <span className="sr-only">Actions</span>,
            label: 'Actions',
            align: 'right',
            cell: (row) => {
                const name = row.name ?? row.key;

                if (row.state === 'new') {
                    return (
                        <Button size="sm" variant="outline" asChild>
                            <Link
                                href={
                                    create({ source: row.source, key: row.key })
                                        .url
                                }
                                aria-label={`Add ${name} to ESB`}
                            >
                                Add to ESB
                            </Link>
                        </Button>
                    );
                }

                if (row.state === 'mapped') return null;

                return (
                    <Button size="sm" variant="ghost" asChild>
                        <Link
                            href={
                                itemMappings({
                                    query: { search: row.code ?? name },
                                }).url
                            }
                            aria-label={`Map ${name}`}
                        >
                            Map
                        </Link>
                    </Button>
                );
            },
        });
    }

    return (
        <>
            <Head title="POS masters" />

            <div className="flex h-full flex-1 flex-col gap-6 p-4">
                <PageHeader
                    title="POS masters"
                    description="Menus and products the POS sent in closing recaps, compared with the ESB's menus by code. Add the ones the ESB does not have."
                />

                <p className="text-muted-foreground text-sm">
                    Payment methods cannot be added here: the ESB has no way to
                    create them.{' '}
                    <Link
                        href={payments().url}
                        className="text-foreground underline underline-offset-4"
                    >
                        Map each POS payment method to an ERP account
                    </Link>{' '}
                    instead.
                </p>

                <FilterBar
                    id="pos-masters"
                    search={{
                        label: 'Name or code',
                        value: form.values.search!,
                        onChange: (value) => form.set('search', value),
                        placeholder: 'Name or code',
                    }}
                    {...form.bar}
                    defaultAdvancedOpen
                >
                    <SelectFilterField
                        id="pos-masters-state"
                        label="Status"
                        anyLabel="Any status"
                        options={STATES.map((state) => ({
                            value: state,
                            label: `${STATE_LABELS[state]} (${counts[state]})`,
                        }))}
                        value={form.values.state ?? ''}
                        onChange={(state) => {
                            form.set('state', state);
                            form.apply({ ...form.values, state });
                        }}
                    />
                </FilterBar>

                <p className="text-muted-foreground text-sm">
                    Compared with {listInfo.menusRead} active ESB menus read at{' '}
                    {formatDateTime(listInfo.readAt)}. A menu that is inactive
                    in the ESB shows as not in ESB.{' '}
                    <Link
                        href={
                            indexRoute({ query: { ...filters, refresh: 1 } })
                                .url
                        }
                        className="text-foreground underline underline-offset-4"
                    >
                        Read the ESB again
                    </Link>
                </p>

                <DataTable
                    caption="POS menus and products"
                    columns={columns}
                    rows={items.data}
                    rowKey={(row) => `${row.source}:${row.key}`}
                    empty="No item to show. Items appear once a closing recap has carried them."
                />

                <ListPagination
                    pagination={fromPaginator(items)}
                    noun="items"
                    onPageChange={form.goToPage}
                />
            </div>
        </>
    );
}
