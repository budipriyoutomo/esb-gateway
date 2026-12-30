<?php

namespace App\Domain\Canonical;

/**
 * A plain point-of-sale menu to create ([ESB-077]), as validated by
 * StorePosMenuRequest: no package, extra, icon or checker. The accounts are
 * the ERP's account descriptions.
 */
readonly class MasterMenuDraft
{
    /**
     * @param  int  $tax  0 no, 1 "Yes, Tax", 2 "Yes, VAT".
     * @param  list<array{id: int, price: int|float}>  $templates  The menu's price on each menu template.
     */
    public function __construct(
        public string $code,
        public string $name,
        public string $shortName,
        public int $categoryDetailId,
        public string $salesAccount,
        public string $cogsAccount,
        public string $discountAccount,
        public int $tax,
        public bool $otherTax,
        public ?int $bomId,
        public ?string $bomName,
        public array $templates,
    ) {}
}
