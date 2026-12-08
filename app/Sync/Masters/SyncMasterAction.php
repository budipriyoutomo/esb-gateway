<?php

namespace App\Sync\Masters;

/**
 * What the operator chose to do with a record on the target (ADR-036). The
 * gateway never chooses.
 */
enum SyncMasterAction: string
{
    case Create = 'create';
    case Update = 'update';

    public function label(): string
    {
        return match ($this) {
            self::Create => 'Create',
            self::Update => 'Update',
        };
    }
}
