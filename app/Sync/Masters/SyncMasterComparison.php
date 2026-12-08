<?php

namespace App\Sync\Masters;

/**
 * What the target holds for a record's key (ADR-036,
 * TODO-master-sync.md §0.3), and so which actions are offered.
 */
enum SyncMasterComparison: string
{
    /** No target record has the key. */
    case New = 'new';

    /** Exactly one target record has the key, and some sent field differs. */
    case Different = 'different';

    /** Exactly one target record has the key, and nothing sent differs. */
    case Same = 'same';

    /** More than one target record has the key. */
    case Ambiguous = 'ambiguous';

    /** The record cannot be sent: a reference has no single match, or the source refuses it. */
    case Blocked = 'blocked';

    /**
     * @return list<SyncMasterAction>
     */
    public function actions(): array
    {
        return match ($this) {
            self::New => [SyncMasterAction::Create],
            self::Different => [SyncMasterAction::Update, SyncMasterAction::Create],
            self::Same, self::Ambiguous, self::Blocked => [],
        };
    }

    public function allows(SyncMasterAction $action): bool
    {
        return in_array($action, $this->actions(), true);
    }

    public function label(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Different => 'Different',
            self::Same => 'Same',
            self::Ambiguous => 'Ambiguous',
            self::Blocked => 'Blocked',
        };
    }
}
