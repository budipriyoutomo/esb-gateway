<?php

namespace App\Sync\Masters;

/**
 * Which kind of master data a stored record is (ADR-036,
 * TODO-master-sync.md).
 *
 * A case is added together with its SyncableMaster implementation in
 * SyncMasterTypes. Supplier category is the first (Phase M4), then customer
 * prices, customers, supplier prices and suppliers, then document templates
 * (owner, 2026-12-16), units of measure and branches (owner, 2026-12-16;
 * branches are compared only, as the ESB cannot write them).
 */
enum SyncMasterType: string
{
    case SupplierCategory = 'supplier-category';
    case CustomerPricelist = 'customer-pricelist';
    case Customer = 'customer';
    case Pricelist = 'pricelist';
    case Supplier = 'supplier';
    case DocumentTemplate = 'document-template';
    case UnitOfMeasure = 'unit';
    case Branch = 'branch';

    public function label(): string
    {
        return match ($this) {
            self::SupplierCategory => 'Supplier category',
            self::CustomerPricelist => 'Customer price',
            self::Customer => 'Customer',
            self::Pricelist => 'Supplier price',
            self::Supplier => 'Supplier',
            self::DocumentTemplate => 'Document template',
            self::UnitOfMeasure => 'Unit of measure',
            self::Branch => 'Branch',
        };
    }

    /** How a message names several of them. */
    public function plural(): string
    {
        return match ($this) {
            self::SupplierCategory => 'supplier categories',
            self::CustomerPricelist => 'customer prices',
            self::Customer => 'customers',
            self::Pricelist => 'supplier prices',
            self::Supplier => 'suppliers',
            self::DocumentTemplate => 'document templates',
            self::UnitOfMeasure => 'units of measure',
            self::Branch => 'branches',
        };
    }
}
