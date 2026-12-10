<?php

namespace App\Sync\Masters;

use RuntimeException;

/**
 * A SyncableMaster wrote to the target, but what the target holds afterwards
 * is not certain; the message tells the operator what to check (e.g. a
 * pricelist proposal that was created but not authorized). The record
 * becomes `unconfirmed`. Never retried.
 */
final class SyncMasterWriteUnconfirmed extends RuntimeException {}
