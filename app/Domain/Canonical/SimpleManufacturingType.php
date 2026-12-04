<?php

namespace App\Domain\Canonical;

/**
 * What a simple manufacturing entry does with its bill of material
 * ([ESB-054]): the vendor's bomTypeID. An assembly turns materials into one
 * product; a disassembly turns one product into several results.
 */
enum SimpleManufacturingType: int
{
    case Assembly = 1;
    case Disassembly = 2;

    public function label(): string
    {
        return match ($this) {
            self::Assembly => 'Assembly',
            self::Disassembly => 'Disassembly',
        };
    }

    /**
     * The vendor's path segment for a create / update ([ESB-056]).
     */
    public function segment(): string
    {
        return match ($this) {
            self::Assembly => 'assembly',
            self::Disassembly => 'disassembly',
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
