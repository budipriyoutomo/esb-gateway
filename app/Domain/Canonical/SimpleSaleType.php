<?php

namespace App\Domain\Canonical;

/**
 * What a simple sale sells ([ESB-058]): the vendor's productSalesTypeID.
 */
enum SimpleSaleType: int
{
    case Goods = 1;
    case Services = 2;

    public function label(): string
    {
        return match ($this) {
            self::Goods => 'Goods',
            self::Services => 'Services',
        };
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $type): array => ['id' => $type->value, 'name' => $type->label()],
            self::cases(),
        );
    }
}
