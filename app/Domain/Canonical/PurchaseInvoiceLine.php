<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One invoiced product on a purchase invoice.
 *
 * `referenceNumber` / `referenceDate` are the document the line was invoiced
 * from (the vendor's `refNum` / `transDate`, e.g. a goods receipt), and
 * `purchaseOrderNumber` the order behind it. Amounts are display-only, as on
 * PurchaseInvoiceSummary.
 *
 * The tax figures `vat`, `vatValue`, `vatTotal`, `dppValue` and `taxRate`
 * are kept under the vendor's own names for the transaction sync (ADR-035),
 * which copies them name for name. They are not shown: the create schema maps
 * `vatTotal` onto a column named `vatValue` and `vatValue` onto one named
 * `vat`, so which figure is which is TBD with the ESB team (open-questions
 * 3.2b). Showing the wrong one as "tax" would be worse than showing none.
 *
 * `qtyGoods` is the received quantity the line invoices, `taxId` an extra tax
 * (besides VAT), and `poPrice` / `poDiscount` the order's figures.
 */
readonly class PurchaseInvoiceLine implements JsonSerializable
{
    public function __construct(
        public ?int $productDetailId,
        public string $productCode,
        public string $productName,
        public ?string $referenceNumber = null,
        public ?string $referenceDate = null,
        public ?string $purchaseOrderNumber = null,
        public ?float $qty = null,
        public ?string $uomName = null,
        public ?float $price = null,
        public ?float $discount = null,
        public ?float $discountPercent = null,
        public ?string $taxName = null,
        public ?float $total = null,
        public ?string $costCenterName = null,
        public ?string $projectName = null,
        public ?float $qtyGoods = null,
        public ?int $taxId = null,
        public ?float $taxRate = null,
        public ?bool $vat = null,
        public ?float $vatValue = null,
        public ?float $vatTotal = null,
        public ?float $dppValue = null,
        public bool $luxuryItem = false,
        public ?float $poPrice = null,
        public ?float $poDiscount = null,
        public ?int $costCenterId = null,
        public ?int $projectId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
