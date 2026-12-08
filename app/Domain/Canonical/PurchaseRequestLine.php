<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One requested product on a purchase request.
 *
 * Quantities are floats because the vendor types them as `number`, not
 * `integer` -- a request can be for 2.5 kg. `minQty`/`maxQty` are the branch's
 * stock bounds for the product, and `suggestionQty` is the provider's own
 * suggestion; all three are informational.
 *
 * `requestProcessId` is not shown, but an update sends every line back with
 * it, so the edit form needs it. `requestTemplateId` is the template the line
 * was picked from: a request without a header template still names one on
 * each line (seen on staging), and the transaction sync matches the line's
 * request process through it.
 */
readonly class PurchaseRequestLine implements JsonSerializable
{
    public function __construct(
        public ?int $productId,
        public ?int $productDetailId,
        public string $productCode,
        public string $productName,
        public ?string $uomName,
        public float $qty,
        public ?string $notes = null,
        public ?float $stock = null,
        public ?float $suggestionQty = null,
        public ?float $minQty = null,
        public ?float $maxQty = null,
        public ?int $requestProcessId = null,
        public ?int $requestTemplateId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
