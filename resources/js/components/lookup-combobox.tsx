import { useRef } from 'react';
import { Combobox } from '@/components/combobox';
import { fetchLookup } from '@/lib/lookups';
import type { LookupKind, LookupOption } from '@/lib/lookups';

/** Kinds that cannot be listed without a branch (LookupKind::requiresBranch()). */
const NEEDS_BRANCH: LookupKind[] = ['transfer-products'];

/** Kinds that cannot be listed without a customer (LookupKind::requiresCustomer()). */
const NEEDS_CUSTOMER: LookupKind[] = ['customer-branches'];

type Props = {
    id: string;
    label: string;
    kind: LookupKind;
    /** Narrows branch-bound lists; required for kinds that need one. */
    branchId?: number | null;
    /** The customer of customer-bound lists; required for kinds that need one. */
    customerId?: number | null;
    value: string | null;
    selectedLabel?: string | null;
    onChange: (option: LookupOption | null) => void;
    placeholder?: string;
    disabled?: boolean;
    debounceMs?: number;
};

/**
 * A Combobox over one of the gateway's lookups (GET /lookups/{kind},
 * [ESB-019]). Only the newest request is kept; older ones are aborted.
 */
export function LookupCombobox({
    kind,
    branchId = null,
    customerId = null,
    placeholder,
    disabled = false,
    ...props
}: Props) {
    const inFlight = useRef<AbortController | null>(null);
    const waitingForBranch = NEEDS_BRANCH.includes(kind) && branchId === null;
    const waitingForCustomer =
        NEEDS_CUSTOMER.includes(kind) && customerId === null;

    function loadOptions(search: string, page: number) {
        inFlight.current?.abort();
        const controller = new AbortController();
        inFlight.current = controller;

        return fetchLookup(
            kind,
            { search, page, branchId, customerId },
            controller.signal,
        );
    }

    return (
        <Combobox<LookupOption>
            {...props}
            loadOptions={loadOptions}
            disabled={disabled || waitingForBranch || waitingForCustomer}
            placeholder={
                waitingForBranch
                    ? 'Choose a branch first'
                    : waitingForCustomer
                      ? 'Choose a customer first'
                      : placeholder
            }
        />
    );
}
