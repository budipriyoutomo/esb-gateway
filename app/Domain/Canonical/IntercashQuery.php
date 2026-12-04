<?php

namespace App\Domain\Canonical;

/**
 * Filters for the intercash list ([ESB-066]). Null is "no filter".
 */
final readonly class IntercashQuery
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 100;

    /**
     * The statuses the vendor documents for the intercash list filter.
     */
    public const STATUSES = [
        1 => 'New',
        3 => 'Authorized',
    ];

    public function __construct(
        public int $page = 1,
        public int $limit = self::DEFAULT_LIMIT,
        public ?string $number = null,
        public ?string $dateFrom = null,
        public ?string $dateTo = null,
        public ?int $sourceBranchId = null,
        public ?int $destinationBranchId = null,
        public ?int $statusId = null,
    ) {}

    /**
     * @return list<array{id: int, name: string}>
     */
    public static function statusOptions(): array
    {
        return array_map(
            static fn (int $id, string $name): array => ['id' => $id, 'name' => $name],
            array_keys(self::STATUSES),
            self::STATUSES,
        );
    }
}
