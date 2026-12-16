<?php

namespace App\Sync\Masters;

use App\Sync\Masters\Types\BranchMaster;
use App\Sync\Masters\Types\CustomerMaster;
use App\Sync\Masters\Types\CustomerPricelistMaster;
use App\Sync\Masters\Types\DocumentTemplateMaster;
use App\Sync\Masters\Types\PricelistMaster;
use App\Sync\Masters\Types\SupplierCategoryMaster;
use App\Sync\Masters\Types\SupplierMaster;
use App\Sync\Masters\Types\UnitOfMeasureMaster;
use Illuminate\Contracts\Container\Container;

/**
 * The SyncableMaster for each SyncMasterType.
 */
final class SyncMasterTypes
{
    public function __construct(private readonly Container $container) {}

    public function for(SyncMasterType $type): SyncableMaster
    {
        return $this->container->make(match ($type) {
            SyncMasterType::SupplierCategory => SupplierCategoryMaster::class,
            SyncMasterType::CustomerPricelist => CustomerPricelistMaster::class,
            SyncMasterType::Customer => CustomerMaster::class,
            SyncMasterType::Pricelist => PricelistMaster::class,
            SyncMasterType::Supplier => SupplierMaster::class,
            SyncMasterType::DocumentTemplate => DocumentTemplateMaster::class,
            SyncMasterType::UnitOfMeasure => UnitOfMeasureMaster::class,
            SyncMasterType::Branch => BranchMaster::class,
        });
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (SyncMasterType $type): array => ['value' => $type->value, 'label' => $type->label()],
            SyncMasterType::cases(),
        );
    }
}
