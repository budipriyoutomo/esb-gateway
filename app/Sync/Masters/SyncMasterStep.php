<?php

namespace App\Sync\Masters;

/**
 * The steps of a master sync (ADR-036): read the source, compare with the
 * target, and send one record with the action the operator chose.
 */
enum SyncMasterStep: string
{
    case Pull = 'pull';
    case Compare = 'compare';
    case Send = 'send';
}
