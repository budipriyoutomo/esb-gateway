import type { ClosingItemSource, ClosingPaymentMapping } from '@/types/closing';

/** Mirrors App\Actions\PosMasters\PosMenuItems::STATES. */
export type PosMenuState = 'new' | 'in-esb' | 'ambiguous' | 'mapped';

export type PosMenuRow = {
    source: ClosingItemSource;
    key: string;
    code: string | null;
    name: string | null;
    recaps: number;
    state: PosMenuState;
    menus: { id: number | null; code: string; name: string }[];
};

/** Mirrors PosMenuItems::find(). */
export type PosMenuItem = {
    source: ClosingItemSource;
    key: string;
    code: string | null;
    name: string | null;
    /** Unit prices in the newest recap that priced it. */
    prices: number[];
};

/** Mirrors PosMenuFormOptions::categories(). */
export type PosMenuCategoryOption = {
    detailId: number;
    label: string;
    salesAccount: string | null;
    cogsAccount: string | null;
    discountAccount: string | null;
};

/** Mirrors App\Actions\PosMasters\PosPaymentMethods::STATES. */
export type PosPaymentState = 'new' | 'unnamed' | 'mapped';

export type PosPaymentRow = {
    paymentMethod: string;
    recaps: number;
    /** What the ESB calls it; Push Sales sends this (ADR-046). */
    esbName: string | null;
    state: PosPaymentState;
    /** Outlets that used the method and have no ERP account for it. */
    missingOutlets: string[];
    accounts: ClosingPaymentMapping[];
};
