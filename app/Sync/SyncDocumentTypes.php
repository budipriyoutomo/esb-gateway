<?php

namespace App\Sync;

use App\Sync\Types\PurchaseRequestSync;
use Illuminate\Contracts\Container\Container;

/**
 * The SyncableDocument for each SyncDocumentType.
 */
final class SyncDocumentTypes
{
    public function __construct(private readonly Container $container) {}

    public function for(SyncDocumentType $type): SyncableDocument
    {
        return $this->container->make(match ($type) {
            SyncDocumentType::PurchaseRequest => PurchaseRequestSync::class,
        });
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (SyncDocumentType $type): array => ['value' => $type->value, 'label' => $type->label()],
            SyncDocumentType::cases(),
        );
    }
}
