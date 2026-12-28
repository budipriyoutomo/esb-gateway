import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

/**
 * Confirms deleting one or several documents picked on a list. The ESB
 * deletes them one call at a time; the outcome arrives as one toast.
 */
export function BulkDeleteDialog({
    url,
    singular,
    plural,
    numbers,
    onClose,
    onDeleted,
}: {
    /** POST target taking { numbers }. */
    url: string;
    /** Lower-case document name, e.g. "purchase order". */
    singular: string;
    plural: string;
    /** What to delete; null keeps the dialog closed. */
    numbers: string[] | null;
    onClose: () => void;
    onDeleted: () => void;
}) {
    const [processing, setProcessing] = useState(false);
    const count = numbers?.length ?? 0;

    function submit() {
        if (numbers === null) {
            return;
        }

        router.post(
            url,
            { numbers },
            {
                preserveScroll: true,
                onStart: () => {
                    setProcessing(true);
                },
                onSuccess: onDeleted,
                onFinish: () => {
                    setProcessing(false);
                    onClose();
                },
            },
        );
    }

    return (
        <Dialog
            open={numbers !== null}
            onOpenChange={(open) => {
                if (!open && !processing) {
                    onClose();
                }
            }}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {count === 1
                            ? `Delete ${numbers?.[0] ?? ''}?`
                            : `Delete ${String(count)} ${plural}?`}
                    </DialogTitle>
                    <DialogDescription>
                        {count === 1
                            ? `The ${singular} is deleted in the ERP straight away. This cannot be undone from the gateway.`
                            : `Each ${singular} is deleted in the ERP straight away, one after another. This cannot be undone from the gateway.`}
                    </DialogDescription>
                </DialogHeader>
                {count > 1 && (
                    <ul className="text-muted-foreground max-h-40 overflow-auto font-mono text-xs">
                        {numbers?.map((number) => (
                            <li key={number}>{number}</li>
                        ))}
                    </ul>
                )}
                <DialogFooter className="gap-2">
                    <Button
                        variant="outline"
                        disabled={processing}
                        onClick={onClose}
                    >
                        Cancel
                    </Button>
                    <Button
                        variant="destructive"
                        disabled={processing}
                        onClick={submit}
                    >
                        {processing
                            ? 'Deleting…'
                            : count === 1
                              ? 'Delete'
                              : `Delete ${String(count)}`}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
