<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * A payment method a branch's POS can take, as ESB OMS get-payment-method
 * names it ([ESB-028]). `type` is the group the ESB lists it under.
 */
readonly class PaymentMethod implements JsonSerializable
{
    public function __construct(
        public string $provider,
        public ?int $id,
        public ?string $code,
        public string $name,
        public ?string $type = null,
    ) {}

    /**
     * Case-insensitive match on the name, code or type.
     */
    public function matches(string $search): bool
    {
        foreach ([$this->name, $this->code, $this->type] as $text) {
            if ($text !== null && mb_stripos($text, $search) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
