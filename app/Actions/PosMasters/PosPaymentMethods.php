<?php

namespace App\Actions\PosMasters;

use App\Actions\ClosingRecaps\ListClosingPayments;
use App\Models\ClosingPaymentMapping;
use App\Models\ClosingPaymentName;

/**
 * The POS's payment methods and whether Push Sales can send each (ADR-045):
 * it needs an ERP account at every outlet that used it, the outlet's own or
 * the method's default (ADR-042), and the ESB's name for it (ADR-046).
 */
class PosPaymentMethods
{
    /** At least one outlet that used it has no ERP account for it. */
    public const STATE_NEW = 'new';

    /** It has its accounts, but nobody said what the ESB calls it. */
    public const STATE_UNNAMED = 'unnamed';

    public const STATE_MAPPED = 'mapped';

    public const STATES = [self::STATE_NEW, self::STATE_UNNAMED, self::STATE_MAPPED];

    public function __construct(private readonly ListClosingPayments $payments) {}

    /**
     * Those lacking an account first, then those lacking a name.
     *
     * @return list<array{paymentMethod: string, recaps: int, esbName: string|null, state: string, missingOutlets: list<string>, accounts: list<array<string, string|null>>}>
     */
    public function all(): array
    {
        $rows = [];
        $names = ClosingPaymentName::query()->pluck('esb_name', 'method_key');

        foreach ($this->payments->handle() as $method) {
            $scopes = array_map(
                static fn (ClosingPaymentMapping $m): string => ClosingPaymentMapping::outletOf($m->outlet_code),
                $method['mappings'],
            );
            $missing = in_array('', $scopes, true) ? [] : array_values(array_diff($method['outlets'], $scopes));
            sort($missing);
            $esbName = $names->get(ClosingPaymentMapping::keyOf($method['paymentMethod']));

            $rows[] = [
                'paymentMethod' => $method['paymentMethod'],
                'recaps' => $method['recaps'],
                'esbName' => $esbName,
                'state' => match (true) {
                    $missing !== [] => self::STATE_NEW,
                    $esbName === null => self::STATE_UNNAMED,
                    default => self::STATE_MAPPED,
                },
                'missingOutlets' => $missing,
                'accounts' => array_map(static fn (ClosingPaymentMapping $m): array => $m->toView(), $method['mappings']),
            ];
        }

        // A stable sort: by name within each state.
        $order = array_flip(self::STATES);
        usort($rows, static fn (array $a, array $b): int => $order[$a['state']] <=> $order[$b['state']]);

        return $rows;
    }

    /**
     * @return array{paymentMethod: string, recaps: int, esbName: string|null, state: string, missingOutlets: list<string>, accounts: list<array<string, string|null>>}|null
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
