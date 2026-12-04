<?php

namespace App\Domain\Canonical;

/**
 * Filters for the receipt list ([ESB-062]). Null is "no filter".
 */
final readonly class ReceiptQuery
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 100;

    /**
     * The statuses the vendor documents for /receipt, in workflow order.
     * The detail sends the id only, so its name is taken from here.
     */
    public const STATUSES = [
        1 => 'New',
        38 => 'Waiting For Approval',
        53 => 'Approved',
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
        public ?int $customerId = null,
        public ?int $paymentId = null,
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
