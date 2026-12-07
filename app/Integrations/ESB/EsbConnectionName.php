<?php

namespace App\Integrations\ESB;

use InvalidArgumentException;

/**
 * The name of an ESB connection (ADR-035).
 *
 * "default" is the connection every existing module uses, backed by
 * config/esb.php and the environment. Any other name exists only as
 * esb_connections rows. A name ends up in cache keys, URLs, and log rows, so it
 * is kept to a short lowercase slug.
 */
final class EsbConnectionName
{
    public const DEFAULT = 'default';

    public const PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/';

    public static function isValid(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1;
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertValid(string $name): string
    {
        if (! self::isValid($name)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid ESB connection name "%s". Use a lowercase slug: a letter, then letters, digits, "-" or "_", at most 32 characters.',
                $name,
            ));
        }

        return $name;
    }
}
