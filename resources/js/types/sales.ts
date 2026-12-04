/** Mirrors App\Domain\Canonical\SimpleSaleSummary ([ESB-058]). */
export type SimpleSaleSummary = {
    provider: string;
    number: string;
    date: string | null;
    branchId: number | null;
    branchName: string | null;
    customerId: number | null;
    customerName: string | null;
    paymentId: number | null;
    paymentName: string | null;
    currencySign: string | null;
    total: number | null;
    vatInvoiceNumber: string | null;
    statusId: number | null;
    statusName: string | null;
    notes: string | null;
};

/** Mirrors App\Domain\Canonical\SimpleSaleLine. */
export type SimpleSaleLine = {
    id: number | null;
    productDetailId: number | null;
    productCode: string | null;
    productName: string | null;
    uomName: string | null;
    qty: number | null;
    price: number | null;
    discount: number | null;
    discountPercent: number | null;
    taxId: number | null;
    taxName: string | null;
    taxRate: number | null;
    vatAmount: number | null;
    total: number | null;
    luxury: boolean | null;
    notes: string | null;
    stock: number | null;
};

/** Mirrors App\Domain\Canonical\SimpleSaleCost. */
export type SimpleSaleCost = {
    id: number | null;
    accountNumber: string;
    accountName: string | null;
    amount: number | null;
    notes: string | null;
};

/** Mirrors App\Domain\Canonical\SimpleSaleVat. */
export type SimpleSaleVat = {
    statusCode: string;
    transactionTypeCode: string;
    additionalInfoId: number | null;
    facilityStampId: number | null;
};

/** Mirrors App\Domain\Canonical\SimpleSale. */
export type SimpleSale = {
    provider: string;
    number: string;
    date: string | null;
    typeId: number | null;
    typeName: string | null;
    branchId: number | null;
    branchName: string | null;
    locationId: number | null;
    locationName: string | null;
    customerId: number | null;
    customerName: string | null;
    customerBranchId: number | null;
    customerBranchName: string | null;
    customerAddress: string | null;
    customerPicName: string | null;
    customerPicPhone: string | null;
    salesRepId: number | null;
    salesRepName: string | null;
    paymentId: number | null;
    paymentName: string | null;
    cashAccountNumber: string | null;
    cashAccountName: string | null;
    dueDays: number | null;
    currencyId: number | null;
    currencySign: string | null;
    rate: number | null;
    vatInvoiceNumber: string | null;
    externalNumber: string | null;
    footNote: string | null;
    notes: string | null;
    costTotal: number | null;
    total: number | null;
    statusId: number | null;
    statusName: string | null;
    vat: SimpleSaleVat | null;
    lines: SimpleSaleLine[];
    costs: SimpleSaleCost[];
    createdBy: string | null;
    createdAt: string | null;
    editedBy: string | null;
    editedAt: string | null;
    authorizedBy: string | null;
    authorizedAt: string | null;
};

/** Mirrors App\Domain\Canonical\SimpleSaleQuery::STATUSES. */
export const SIMPLE_SALE_STATUS = {
    new: 1,
    rejected: 2,
    authorized: 3,
} as const;

/** Mirrors App\Domain\Canonical\SimpleSalePayment. */
export const SIMPLE_SALE_PAYMENT = {
    cash: 1,
    credit: 2,
} as const;
