<?php

namespace App\Domain\Canonical;

/**
 * How a receipt is paid ([ESB-062]): the vendor's paymentID, "1 = Cash,
 * 2 = Credit", documented on /receipt itself. A cash receipt names the cash /
 * bank account the money goes to; a credit receipt names a customer and a
 * credit term. The Cash Received menu is the receipt list locked to Cash.
 */
enum ReceiptPayment: int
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
