<?php

namespace App\Domain\Canonical;

/**
 * One page of the receipt list.
 */
final readonly class ReceiptPage
{
    /**
     * @param  list<ReceiptSummary>  $receipts
     */
    public function __construct(
        public array $receipts,
        public ?Pagination $pagination,
    ) {}
}
