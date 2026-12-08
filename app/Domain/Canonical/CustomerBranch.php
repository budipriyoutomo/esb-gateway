<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * A customer's own branch (delivery address name, [ESB-074]). Not a company
 * branch. The id is null for one not saved yet.
 */
readonly class CustomerBranch implements JsonSerializable
{
    public function __construct(
        public ?int $id,
        public string $name,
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
