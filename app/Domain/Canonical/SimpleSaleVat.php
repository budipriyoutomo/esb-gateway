<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * A simple sale's VAT facility data ([ESB-058]): the tax invoice status and
 * transaction type codes, with optional additional-info and facility-stamp
 * ids. The gateway does not edit it; an update sends it back unchanged
 * ([ESB-060]).
 */
readonly class SimpleSaleVat implements JsonSerializable
{
    public function __construct(
        public string $statusCode,
        public string $transactionTypeCode,
        public ?int $additionalInfoId = null,
        public ?int $facilityStampId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
