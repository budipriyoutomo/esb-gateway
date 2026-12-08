<?php

namespace App\Sync\Masters;

/**
 * Which kind of master data a stored record is (ADR-036,
 * TODO-master-sync.md).
 *
 * A case is added together with its SyncableMaster implementation in
 * SyncMasterTypes. Supplier category is the first (Phase M4).
 */
enum SyncMasterType: string
{
    case SupplierCategory = 'supplier-category';

    public function label(): string
    {
        return match ($this) {
            self::SupplierCategory => 'Supplier category',
        };
    }

    /** How a message names several of them. */
    public function plural(): string
    {
        return match ($this) {
            self::SupplierCategory => 'supplier categories',
        };
    }
}
