<?php

namespace App\Sync\Masters;

use JsonSerializable;

/**
 * One field an update would change on the target: from what the target holds
 * now to what the source holds.
 */
final readonly class SyncFieldDifference implements JsonSerializable
{
    public function __construct(
        public string $field,
        public string $label,
        public mixed $target,
        public mixed $source,
    ) {}

    /**
     * @return array{field: string, label: string, target: mixed, source: mixed}
     */
    public function jsonSerialize(): array
    {
        return [
            'field' => $this->field,
            'label' => $this->label,
            'target' => $this->target,
            'source' => $this->source,
        ];
    }
}
