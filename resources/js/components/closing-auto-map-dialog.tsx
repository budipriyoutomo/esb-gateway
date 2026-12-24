import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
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
import { apply, preview } from '@/routes/closing-mappings/items/auto-map';
import type { ClosingItemSource } from '@/types/closing';
import { SOURCE_LABELS } from '@/types/closing';

type EsbMenu = { id: number; code: string; name: string };

type PreviewItem = {
    source: ClosingItemSource;
    key: string;
    code: string | null;
    name: string | null;
};

export type AutoMapPreview = {
    menusRead: number;
    matched: (PreviewItem & {
        menu: EsbMenu;
        bom: { id: number; name: string | null } | null;
    })[];
    ambiguous: (PreviewItem & { menus: EsbMenu[] })[];
    unmatched: PreviewItem[];
    /** ADR-043: closing menus mapped without a BOM, and the BOM their ESB menu has. */
    bomFills: (PreviewItem & {
        menu: EsbMenu;
        bom: { id: number; name: string | null };
    })[];
    /** ESB menus that name a BOM no single ERP BOM carries. */
    bomNotFound: (PreviewItem & { esbBomName: string })[];
};

const GENERIC_ERROR = 'The ESB master menu could not be read. Try again.';

const itemId = (item: PreviewItem) => `${item.source}|${item.key}`;
const itemLabel = (item: PreviewItem) => item.name ?? item.code ?? item.key;
const plural = (count: number, one: string, many: string) =>
    `${count} ${count === 1 ? one : many}`;

/** The matched list's columns from sm up: tick, item, ESB menu, BOM. */
const ROW_COLUMNS =
    'sm:grid-cols-[auto_minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1fr)] sm:items-start';

function bomLabel(
    item: AutoMapPreview['matched'][number],
    unfoundName: string | undefined,
): string {
    if (item.source !== 'closing') return 'Not used';
    if (item.bom === null && unfoundName !== undefined) {
        return `“${unfoundName}” not found in the ERP: pick by hand later`;
    }
    if (item.bom === null) return 'None in the ESB: pick by hand later';

    return item.bom.name ?? `#${item.bom.id}`;
}

async function fetchPreview(signal: AbortSignal): Promise<AutoMapPreview> {
    const response = await fetch(preview().url, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        signal,
    });
    const body: unknown = await response.json().catch(() => null);

    if (!response.ok) {
        throw new Error(
            typeof body === 'object' &&
                body !== null &&
                'message' in body &&
                typeof body.message === 'string'
                ? body.message
                : GENERIC_ERROR,
        );
    }

    return body as AutoMapPreview;
}

/**
 * ADR-041: the unmapped items whose code is on exactly one FnB menu, for the
 * operator to keep or drop before they are mapped; ADR-043: and the mapped
 * closing menus whose missing BOM their ESB menu supplies. The server
 * matches again on apply; only the kept items are sent.
 */
export function ClosingAutoMapDialog({ onClose }: { onClose: () => void }) {
    const [result, setResult] = useState<AutoMapPreview | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [kept, setKept] = useState<Set<string>>(new Set());
    const [processing, setProcessing] = useState(false);

    useEffect(() => {
        const controller = new AbortController();

        fetchPreview(controller.signal)
            .then((body) => {
                setResult(body);
                setKept(
                    new Set([...body.matched, ...body.bomFills].map(itemId)),
                );
            })
            .catch((reason: unknown) => {
                if (controller.signal.aborted) return;
                setError(
                    reason instanceof Error ? reason.message : GENERIC_ERROR,
                );
            });

        return () => {
            controller.abort();
        };
    }, []);

    function toggle(id: string, on: boolean) {
        setKept((current) => {
            const next = new Set(current);
            if (on) next.add(id);
            else next.delete(id);

            return next;
        });
    }

    function submit() {
        if (!result) return;
        const items = [...result.matched, ...result.bomFills]
            .filter((item) => kept.has(itemId(item)))
            .map(({ source, key }) => ({ source, key }));

        router.post(
            apply().url,
            { items },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: onClose,
            },
        );
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open) onClose();
            }}
        >
            {/* Header and footer stay put; only the body scrolls, and the
                dialog never grows past the screen. */}
            <DialogContent className="flex max-h-[90dvh] flex-col gap-4 p-4 sm:max-w-3xl sm:p-6">
                <DialogHeader className="pr-6">
                    <DialogTitle>Auto-map by code</DialogTitle>
                    <DialogDescription>
                        Each unmapped item whose code is on exactly one ESB menu
                        is mapped to it, and a mapped closing menu without a
                        bill of material takes its ESB menu's. Untick what
                        should not change.
                    </DialogDescription>
                </DialogHeader>

                <div className="-mx-4 min-h-0 flex-1 overflow-y-auto px-4 sm:-mx-6 sm:px-6">
                    {error && (
                        <p role="alert" className="text-destructive text-sm">
                            {error}
                        </p>
                    )}

                    {!error && !result && (
                        <p
                            role="status"
                            className="text-muted-foreground text-sm"
                        >
                            Reading the ESB master menu…
                        </p>
                    )}

                    {result && (
                        <div className="grid gap-4">
                            <p className="text-muted-foreground text-sm">
                                {plural(
                                    result.menusRead,
                                    'ESB menu',
                                    'ESB menus',
                                )}{' '}
                                read.{' '}
                                {plural(
                                    result.matched.length,
                                    'item matches',
                                    'items match',
                                )}{' '}
                                by code.
                            </p>

                            {result.matched.length > 0 && (
                                <div className="rounded-md border text-sm">
                                    {/* Column heads from sm up; below that each
                                    row is a card with its own labels. */}
                                    <div
                                        aria-hidden="true"
                                        className={`bg-muted/50 text-muted-foreground hidden px-3 py-2 text-xs font-medium sm:grid ${ROW_COLUMNS}`}
                                    >
                                        <span />
                                        <span>Item</span>
                                        <span>ESB menu</span>
                                        <span>Bill of material</span>
                                    </div>
                                    <ul className="divide-y">
                                        {result.matched.map((item) => (
                                            <li
                                                key={itemId(item)}
                                                className={`grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1 px-3 py-2 ${ROW_COLUMNS}`}
                                            >
                                                <Checkbox
                                                    className="row-span-3 mt-0.5 sm:row-span-1"
                                                    aria-label={`Map ${itemLabel(item)}`}
                                                    checked={kept.has(
                                                        itemId(item),
                                                    )}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) => {
                                                        toggle(
                                                            itemId(item),
                                                            checked === true,
                                                        );
                                                    }}
                                                />
                                                <div className="grid min-w-0">
                                                    <span className="font-medium break-words">
                                                        {itemLabel(item)}
                                                    </span>
                                                    <span className="text-muted-foreground text-xs break-words">
                                                        {
                                                            SOURCE_LABELS[
                                                                item.source
                                                            ]
                                                        }
                                                        {item.code
                                                            ? ` · ${item.code}`
                                                            : ''}
                                                    </span>
                                                </div>
                                                <div className="min-w-0 break-words">
                                                    <span className="text-muted-foreground text-xs sm:hidden">
                                                        ESB menu:{' '}
                                                    </span>
                                                    {item.menu.code} ·{' '}
                                                    {item.menu.name}
                                                </div>
                                                <div className="min-w-0 break-words">
                                                    <span className="text-muted-foreground text-xs sm:hidden">
                                                        BOM:{' '}
                                                    </span>
                                                    {bomLabel(
                                                        item,
                                                        result.bomNotFound.find(
                                                            (other) =>
                                                                itemId(
                                                                    other,
                                                                ) ===
                                                                itemId(item),
                                                        )?.esbBomName,
                                                    )}
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            {result.bomFills.length > 0 && (
                                <div className="grid gap-2 text-sm">
                                    <p className="font-medium">
                                        {plural(
                                            result.bomFills.length,
                                            'mapped menu has',
                                            'mapped menus have',
                                        )}{' '}
                                        no bill of material; its ESB menu has
                                        one.
                                    </p>
                                    <ul className="divide-y rounded-md border">
                                        {result.bomFills.map((item) => (
                                            <li
                                                key={itemId(item)}
                                                className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1 px-3 py-2 sm:grid-cols-[auto_minmax(0,1.2fr)_minmax(0,1fr)] sm:items-start"
                                            >
                                                <Checkbox
                                                    className="row-span-2 mt-0.5 sm:row-span-1"
                                                    aria-label={`Fill the BOM of ${itemLabel(item)}`}
                                                    checked={kept.has(
                                                        itemId(item),
                                                    )}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) => {
                                                        toggle(
                                                            itemId(item),
                                                            checked === true,
                                                        );
                                                    }}
                                                />
                                                <div className="grid min-w-0">
                                                    <span className="font-medium break-words">
                                                        {itemLabel(item)}
                                                    </span>
                                                    <span className="text-muted-foreground text-xs break-words">
                                                        {item.menu.code} ·{' '}
                                                        {item.menu.name}
                                                    </span>
                                                </div>
                                                <div className="min-w-0 break-words">
                                                    <span className="text-muted-foreground text-xs sm:hidden">
                                                        BOM:{' '}
                                                    </span>
                                                    {item.bom.name ??
                                                        `#${item.bom.id}`}
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            {result.bomNotFound.length > 0 && (
                                <div className="text-sm">
                                    <p className="font-medium">
                                        {plural(
                                            result.bomNotFound.length,
                                            "ESB menu's bill of material is",
                                            "ESB menus' bills of material are",
                                        )}{' '}
                                        not a single ERP bill of material by
                                        that name: pick by hand.
                                    </p>
                                    <ul className="text-muted-foreground list-disc pl-5 break-words">
                                        {result.bomNotFound.map((item) => (
                                            <li key={itemId(item)}>
                                                {itemLabel(item)}: “
                                                {item.esbBomName}”
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            {result.ambiguous.length > 0 && (
                                <div className="text-sm">
                                    <p className="font-medium">
                                        {plural(
                                            result.ambiguous.length,
                                            'code is on more than one ESB menu',
                                            'codes are on more than one ESB menu',
                                        )}
                                        : map by hand.
                                    </p>
                                    <ul className="text-muted-foreground list-disc pl-5 break-words">
                                        {result.ambiguous.map((item) => (
                                            <li key={itemId(item)}>
                                                {itemLabel(item)} ({item.code}):{' '}
                                                {item.menus
                                                    .map(
                                                        (menu) =>
                                                            `${menu.code} · ${menu.name}`,
                                                    )
                                                    .join(', ')}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            {result.unmatched.length > 0 && (
                                <div className="text-sm">
                                    <p className="font-medium">
                                        {plural(
                                            result.unmatched.length,
                                            'item has no ESB menu with its code',
                                            'items have no ESB menu with their code',
                                        )}
                                        : map by hand.
                                    </p>
                                    <ul className="text-muted-foreground list-disc pl-5 break-words">
                                        {result.unmatched.map((item) => (
                                            <li key={itemId(item)}>
                                                {itemLabel(item)}
                                                {item.code
                                                    ? ` (${item.code})`
                                                    : ''}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </div>
                    )}
                </div>

                <DialogFooter className="shrink-0">
                    <Button type="button" variant="outline" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        disabled={!result || kept.size === 0 || processing}
                        onClick={submit}
                    >
                        Apply {plural(kept.size, 'change', 'changes')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
