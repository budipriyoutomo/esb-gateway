// Receipts / Cash Received ([ESB-062]) and intercash ([ESB-066]).

export type ReceiptSummary = {
    provider: string;
    number: string;
    date: string | null;
    branchName: string | null;
    customerName: string | null;
    paymentName: string | null;
    total: number | null;
    statusId: number | null;
    statusName: string | null;
    notes: string | null;
};

export type ReceiptLine = {
    branchId: number | null;
    accountNumber: string;
    accountName: string | null;
    description: string | null;
    amount: number | null;
};

export type Receipt = {
    provider: string;
    number: string;
    date: string | null;
    dueDate: string | null;
    branchId: number | null;
    customerId: number | null;
    customerName: string | null;
    paymentId: number | null;
    paymentName: string | null;
    creditTermDays: number | null;
    currencyId: number | null;
    currencyName: string | null;
    currencySign: string | null;
    rate: number | null;
    cashAccountNumber: string | null;
    cashAccountName: string | null;
    reference: string | null;
    notes: string | null;
    total: number | null;
    statusId: number | null;
    statusName: string | null;
    attachments: string[];
    lines: ReceiptLine[];
    createdBy: string | null;
    createdAt: string | null;
    editedBy: string | null;
    editedAt: string | null;
    authorizedBy: string | null;
    authorizedAt: string | null;
};

/** The vendor's paymentID on /receipt. */
export const RECEIPT_PAYMENT = {
    cash: 1,
    credit: 2,
} as const;

/** The receipt statuses the vendor documents (ReceiptQuery::STATUSES). */
export const RECEIPT_STATUS = {
    new: 1,
    rejected: 2,
    authorized: 3,
    waitingForApproval: 38,
    approved: 53,
} as const;

/** The intercash statuses the vendor documents (IntercashQuery::STATUSES). */
export const INTERCASH_STATUS = {
    new: 1,
    authorized: 3,
} as const;

export type IntercashSummary = {
    provider: string;
    number: string;
    date: string | null;
    sourceBranchId: number | null;
    sourceBranchName: string | null;
    sourceAccountNumber: string | null;
    destinationBranchId: number | null;
    destinationBranchName: string | null;
    destinationAccountNumber: string | null;
    sourceTotal: number | null;
    statusId: number | null;
    statusName: string | null;
    notes: string | null;
};

export type Intercash = IntercashSummary & {
    amount: number | null;
    sourceAccountName: string | null;
    sourceCurrencyId: number | null;
    sourceCurrencySign: string | null;
    sourceRate: number | null;
    destinationAccountName: string | null;
    destinationCurrencyId: number | null;
    destinationCurrencySign: string | null;
    destinationRate: number | null;
    destinationTotal: number | null;
    otherExpenses: number | null;
    otherExpensesAccountNumber: string | null;
    otherExpensesAccountName: string | null;
    attachments: string[];
    createdBy: string | null;
    createdAt: string | null;
    editedBy: string | null;
    editedAt: string | null;
    authorizedBy: string | null;
    authorizedAt: string | null;
};
