<?php

namespace App\Domain\Canonical;

/**
 * One account line of a receipt to send ([ESB-064]).
 */
final readonly class ReceiptDraftLine
{
    public function __construct(
        public int $branchId,
        public string $accountNumber,
        public string $description,
        public int|float $amount,
    ) {}
}
