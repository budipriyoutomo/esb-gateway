<?php

namespace App\Sync;

use RuntimeException;

/**
 * A source reference with no single match on the target. The message is the
 * block reason an operator reads, so it names the reference and both sides.
 */
final class UnresolvedReference extends RuntimeException {}
