<?php

namespace App\Domain\Canonical;

/**
 * One product (in one unit) and its price on a pricelist draft.
 *
 * A whole price is held as an integer, so the body carries `19000` rather
 * than json_encode's `19000.0`; a fractional price stays a float. Both are
 * valid for the vendor's `number`. (Suspected on 2026-12-14 of causing the
 * ESB's "invalid JSON syntax" refusal of pricelist creates; it did not -- the
 * refusal stayed with `19000`. Kept as the plainer form.)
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
