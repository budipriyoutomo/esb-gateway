<?php

namespace App\Sync\Masters;

use App\Sync\Masters\Types\CustomerPricelistMaster;
use App\Sync\Masters\Types\SupplierCategoryMaster;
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
