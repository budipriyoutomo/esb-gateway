<?php

namespace App\Domain\Canonical;

/**
 * Which create / update variant the ERP company accepts ([ESB-056]): it
 * depends on the company's "material usage" setting, so only one works.
 * Standard takes the BOM's formula; Actual takes the quantities actually
 * used and made.
 */
enum SimpleManufacturingCosting: string
{
    case Standard = 'standard';
    case Actual = 'actual';

    /**
     * The configured default, or Standard when the setting is missing or
     * unknown.
     */
    public static function configured(): self
    {
        $value = config('esb.simple_manufacturing.costing');

        return is_string($value) ? (self::tryFrom($value) ?? self::Standard) : self::Standard;
    }
}
