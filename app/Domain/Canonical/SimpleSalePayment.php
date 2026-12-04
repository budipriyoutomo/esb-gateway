<?php

namespace App\Domain\Canonical;

/**
 * How a simple sale is paid ([ESB-058]): the vendor's paymentID, "1 = cash,
 * 2 = credit" (documented on the customer master). A cash sale names the
 * cash / bank account (coaNo) the money goes to.
 */
enum SimpleSalePayment: int
{
    case Cash = 1;
    case Credit = 2;

    public function label(): string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::Credit => 'Credit',
        };
    }

    /** For audit rows, e.g. "cash". */
    public function key(): string
    {
        return strtolower($this->label());
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $payment): array => ['id' => $payment->value, 'name' => $payment->label()],
            self::cases(),
        );
    }
}
