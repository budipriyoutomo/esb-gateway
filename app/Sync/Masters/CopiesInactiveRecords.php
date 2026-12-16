<?php

namespace App\Sync\Masters;

/**
 * A SyncableMaster whose records inactive at the source are still compared
 * and may be created on the target -- inactive, as the source holds them --
 * instead of being blocked by CompareSyncMasters' general rule (ADR-036).
 *
 * The type itself must never let such a record deactivate an existing
 * target record: the sync takes nothing away. Document templates only
 * (owner, 2026-12-16).
 */
interface CopiesInactiveRecords {}
