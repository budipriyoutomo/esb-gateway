<?php

namespace App\Domain\Canonical;

/**
 * Filters for the simple manufacturing list ([ESB-054]). Null is "no
 * filter".
 */
final readonly class SimpleManufacturingQuery
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 100;

    /**
     * The statuses the vendor documents, in workflow order.
     */
    public const STATUSES = [
        1 => 'New',
        3 => 'Authorized',
        2 => 'Rejected',
    ];

    public function __construct(
        public int $page = 1,
        public int $limit = self::DEFAULT_LIMIT,
        public ?string $number = null,
        public ?string $dateFrom = null,
        public ?string $dateTo = null,
        public ?int $branchId = null,
        public ?int $typeId = null,
        public ?string $bomName = null,
        public ?int $statusId = null,
    ) {}
}
