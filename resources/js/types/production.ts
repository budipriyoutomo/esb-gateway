/** Mirrors App\Domain\Canonical\SimpleManufacturingSummary ([ESB-054]). */
export type SimpleManufacturingSummary = {
    provider: string;
    number: string;
    date: string | null;
    bomId: number | null;
    bomCode: string | null;
    bomName: string | null;
    typeId: number | null;
    typeName: string | null;
    branchId: number | null;
    branchName: string | null;
    qty: number | null;
    statusId: number | null;
    statusName: string | null;
};

/** Mirrors App\Domain\Canonical\SimpleManufacturingItem. */
export type SimpleManufacturingItem = {
    id: number | null;
    productDetailId: number | null;
    productCode: string | null;
    productName: string | null;
    uomName: string | null;
    formulaQty: number | null;
    qty: number | null;
    stockQty: number | null;
    hpp: number | null;
    expiredDate: string | null;
    weightFactor: number | null;
    actualTotalQty: number | null;
};

/** Mirrors App\Domain\Canonical\SimpleManufacturing. */
export type SimpleManufacturing = {
    provider: string;
    number: string;
    date: string | null;
    notes: string | null;
    typeId: number | null;
    typeName: string | null;
    bomId: number | null;
    bomCode: string | null;
    bomName: string | null;
    productCode: string | null;
    productName: string | null;
    uomName: string | null;
    qty: number | null;
    branchId: number | null;
    branchName: string | null;
    originLocationId: number | null;
    originLocationName: string | null;
    destinationLocationId: number | null;
    destinationLocationName: string | null;
    statusId: number | null;
    statusName: string | null;
    materials: SimpleManufacturingItem[];
    results: SimpleManufacturingItem[];
    stockUsed: boolean | null;
    createdBy: string | null;
    createdAt: string | null;
    editedBy: string | null;
    editedAt: string | null;
    authorizedBy: string | null;
    authorizedAt: string | null;
};

/** Mirrors App\Domain\Canonical\SimpleManufacturingQuery::STATUSES. */
export const SIMPLE_MANUFACTURING_STATUS = {
    new: 1,
    rejected: 2,
    authorized: 3,
} as const;

/** The vendor deletes a new or an authorized entry (not one whose stock was used). */
export const SIMPLE_MANUFACTURING_DELETABLE_STATUSES: number[] = [
    SIMPLE_MANUFACTURING_STATUS.new,
    SIMPLE_MANUFACTURING_STATUS.authorized,
];

/** Mirrors App\Domain\Canonical\SimpleManufacturingType. */
export const SIMPLE_MANUFACTURING_TYPE = {
    assembly: 1,
    disassembly: 2,
} as const;

/** Mirrors App\Domain\Canonical\SimpleManufacturingCosting. */
export type SimpleManufacturingCosting = 'standard' | 'actual';
