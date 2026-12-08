<?php

namespace App\Sync\Masters;

/**
 * Which kind of master data a stored record is (ADR-036,
 * TODO-master-sync.md).
 *
 * A case is added together with its SyncableMaster implementation in
 * SyncMasterTypes. Supplier category is the first (Phase M4), then customer
 * prices.
 */
enum SyncMasterType: string
{
    case SupplierCategory = 'supplier-category';
    case CustomerPricelist = 'customer-pricelist';
    case Customer = 'customer';

    public function label(): string
    {
        return match ($this) {
            self::SupplierCategory => 'Supplier category',
            self::CustomerPricelist => 'Customer price',
            self::Customer => 'Customer',
        };
    }

    /** How a message names several of them. */
    public function plural(): string
    {
        return match ($this) {
            self::SupplierCategory => 'supplier categories',
            self::CustomerPricelist => 'customer prices',
            self::Customer => 'customers',
        };
    }
}
