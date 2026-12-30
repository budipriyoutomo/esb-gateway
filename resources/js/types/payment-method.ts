/** Mirrors App\Domain\Canonical\PaymentMethod. */
export type PaymentMethod = {
    provider: string;
    id: number | null;
    code: string | null;
    name: string;
    type: string | null;
};
