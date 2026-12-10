<?php

namespace App\Sync\Masters;

use RuntimeException;

/**
 * A SyncableMaster stopped a send before writing anything, for the reason in
 * the message (e.g. a check read before the write disagreed, or failed).
 * The record goes back to what it was.
 */
final class SyncMasterNotWritten extends RuntimeException {}
