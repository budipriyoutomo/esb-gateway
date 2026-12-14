<?php

namespace App\Domain\Canonical;

/**
 * One product (in one unit) and its price on a pricelist draft.
 *
 * A whole price is held as an integer. json_encode writes a whole float as
 * `19000.0`, and the ESB refuses that with "invalid JSON syntax please check
 * your payload" (customer pricelist create, production, 2026-12-14); `19000`
 * is accepted. A fractional price stays a float.
 */
final readonly class PricelistDraftLine
{
    public int|float $price;

    public function __construct(
        public int $productDetailId,
        int|float $price,
    ) {
        $this->price = is_float($price) && is_finite($price) && floor($price) === $price && abs($price) < PHP_INT_MAX
            ? (int) $price
            : $price;
    }
}
