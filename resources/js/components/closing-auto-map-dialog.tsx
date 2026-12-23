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
};

const GENERIC_ERROR = 'The ESB master menu could not be read. Try again.';

const itemId = (item: PreviewItem) => `${item.source}|${item.key}`;
const itemLabel = (item: PreviewItem) => item.name ?? item.code ?? item.key;
const plural = (count: number, one: string, many: string) =>
    `${count} ${count === 1 ? one : many}`;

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
 * operator to keep or drop before they are mapped. The server matches again
 * on apply; only the kept items are sent.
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
                setKept(new Set(body.matched.map(itemId)));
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
        const items = result.matched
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
            <DialogContent className="sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>Auto-map by code</DialogTitle>
                    <DialogDescription>
                        Each unmapped item whose code is on exactly one ESB menu
                        is mapped to it. A closing menu takes that menu's bill
                        of material. Untick what should not be mapped.
                    </DialogDescription>
                </DialogHeader>

                {error && (
                    <p role="alert" className="text-destructive text-sm">
                        {error}
                    </p>
                )}

                {!error && !result && (
                    <p role="status" className="text-muted-foreground text-sm">
                        Reading the ESB master menu…
                    </p>
                )}

                {result && (
                    <div className="grid gap-4">
                        <p className="text-muted-foreground text-sm">
                            {plural(result.menusRead, 'ESB menu', 'ESB menus')}{' '}
                            read.{' '}
                            {plural(
                                result.matched.length,
                                'item matches',
                                'items match',
                            )}{' '}
                            by code.
                        </p>

                        {result.matched.length > 0 && (
                            <div className="max-h-80 overflow-y-auto rounded-md border">
                                <table className="w-full text-sm">
                                    <thead className="bg-muted/50 text-left">
                                        <tr>
                                            <th className="w-10 p-2">
                                                <span className="sr-only">
                                                    Map
                                                </span>
                                            </th>
                                            <th className="p-2">Item</th>
                                            <th className="p-2">ESB menu</th>
                                            <th className="p-2">
                                                Bill of material
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {result.matched.map((item) => (
                                            <tr
                                                key={itemId(item)}
                                                className="border-t"
                                            >
                                                <td className="p-2">
                                                    <Checkbox
                                                        aria-label={`Map ${itemLabel(item)}`}
                                                        checked={kept.has(
                                                            itemId(item),
                                                        )}
                                                        onCheckedChange={(
                                                            checked,
                                                        ) => {
                                                            toggle(
                                                                itemId(item),
                                                                checked ===
                                                                    true,
                                                            );
                                                        }}
                                                    />
                                                </td>
                                                <td className="p-2">
                                                    <div className="grid">
                                                        <span className="font-medium">
                                                            {itemLabel(item)}
                                                        </span>
                                                        <span className="text-muted-foreground text-xs">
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
                                                </td>
                                                <td className="p-2">
                                                    {item.menu.code} ·{' '}
                                                    {item.menu.name}
                                                </td>
                                                <td className="p-2">
                                                    {item.source === 'closing'
                                                        ? (item.bom?.name ??
                                                          (item.bom
                                                              ? `#${item.bom.id}`
                                                              : 'None in the ESB: pick by hand later'))
                                                        : 'Not used'}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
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
                                <ul className="text-muted-foreground list-disc pl-5">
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
                                <ul className="text-muted-foreground list-disc pl-5">
                                    {result.unmatched.map((item) => (
                                        <li key={itemId(item)}>
                                            {itemLabel(item)}
                                            {item.code ? ` (${item.code})` : ''}
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </div>
                )}

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        disabled={!result || kept.size === 0 || processing}
                        onClick={submit}
                    >
                        Map {plural(kept.size, 'item', 'items')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
