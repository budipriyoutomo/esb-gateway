<?php

namespace App\Sync;

/**
 * What a pull asks the source for. Values are already validated.
 */
final readonly class SyncPullFilter
{
    /**
     * @param  list<int>  $branchIds  Empty means every branch the source credential sees.
     */
    public function __construct(
        public string $dateFrom,
        public string $dateTo,
        public array $branchIds = [],
    ) {}

    /**
     * @param  array<string, mixed>  $filters  a sync run's stored filters
     */
    public static function fromArray(array $filters): self
    {
        $branchIds = is_array($filters['branch_ids'] ?? null) ? $filters['branch_ids'] : [];

        return new self(
            dateFrom: (string) ($filters['date_from'] ?? ''),
            dateTo: (string) ($filters['date_to'] ?? ''),
            branchIds: array_values(array_map('intval', $branchIds)),
        );
    }

    /**
     * @return array{date_from: string, date_to: string, branch_ids: list<int>}
     */
    public function toArray(): array
    {
        return [
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
            'branch_ids' => $this->branchIds,
        ];
    }
}
