<?php

namespace App\Actions\TransactionSync;

use RuntimeException;

/**
 * Ends a push run early (PushSyncDocuments); the message says which
 * document and why.
 */
final class PushStopped extends RuntimeException {}
