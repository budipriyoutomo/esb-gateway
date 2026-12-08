<?php

namespace App\Sync;

/**
 * The three steps of a transaction sync (Usulan §6.1). Pull exists since
 * Phase 2, validate since Phase 3, push since Phase 4.
 */
enum SyncStep: string
{
    case Pull = 'pull';
    case Validate = 'validate';
    case Push = 'push';
}
