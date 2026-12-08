<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * A customer's contact person (the ERP's PIC, [ESB-074]). The id is the
 * ERP's row id: null for a contact not saved yet.
 */
readonly class CustomerContact implements JsonSerializable
{
    public function __construct(
        public ?int $id,
        public ?int $greetingId,
        public string $name,
        public ?string $cellPhone,
        public ?string $email,
        public bool $isDefault,
        public bool $sendSoEmail,
        public bool $active,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
