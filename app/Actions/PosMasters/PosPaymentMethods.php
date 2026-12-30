<?php

namespace App\Actions\PosMasters;

use App\Actions\ClosingRecaps\ListClosingPayments;
use App\Models\ClosingPaymentMapping;

/**
 * The POS's payment methods and whether Push Sales can book each at every
 * outlet that used it (ADR-045): at the outlet's own account, else the
 * method's default (ADR-042).
 */
class PosPaymentMethods
{
    /** At least one outlet that used it has no ERP account for it. */
    public const STATE_NEW = 'new';

    public const STATE_MAPPED = 'mapped';

    public const STATES = [self::STATE_NEW, self::STATE_MAPPED];

    public function __construct(private readonly ListClosingPayments $payments) {}

    /**
     * Those lacking an account first.
     *
     * @return list<array{paymentMethod: string, recaps: int, state: string, missingOutlets: list<string>, accounts: list<array<string, string|null>>}>
     */
    public function all(): array
    {
        $rows = [];

        foreach ($this->payments->handle() as $method) {
            $scopes = array_map(
                static fn (ClosingPaymentMapping $m): string => ClosingPaymentMapping::outletOf($m->outlet_code),
                $method['mappings'],
            );
            $missing = in_array('', $scopes, true) ? [] : array_values(array_diff($method['outlets'], $scopes));
            sort($missing);

            $rows[] = [
                'paymentMethod' => $method['paymentMethod'],
                'recaps' => $method['recaps'],
                'state' => $missing === [] ? self::STATE_MAPPED : self::STATE_NEW,
                'missingOutlets' => $missing,
                'accounts' => array_map(static fn (ClosingPaymentMapping $m): array => $m->toView(), $method['mappings']),
            ];
        }

        // A stable sort: by name within each state.
        usort($rows, static fn (array $a, array $b): int => ($a['state'] === self::STATE_MAPPED) <=> ($b['state'] === self::STATE_MAPPED));

        return $rows;
    }

    /**
     * @return array{paymentMethod: string, recaps: int, state: string, missingOutlets: list<string>, accounts: list<array<string, string|null>>}|null
     */
    public function find(string $paymentMethod): ?array
    {
        $key = ClosingPaymentMapping::keyOf($paymentMethod);

        foreach ($this->all() as $row) {
            if (ClosingPaymentMapping::keyOf($row['paymentMethod']) === $key) {
                return $row;
            }
        }

        return null;
    }
}
