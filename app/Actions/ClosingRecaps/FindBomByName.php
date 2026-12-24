<?php

namespace App\Actions\ClosingRecaps;

use App\Domain\Canonical\LookupKind;
use App\Domain\Canonical\LookupQuery;
use App\Integrations\Contracts\LookupSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * The Core BOM an FnB menu names without numbering it (ADR-043). Core is
 * searched by name, and only a single active BOM whose name is exactly that
 * one, case and surrounding spaces ignored, is taken. Each name is asked for
 * once per instance.
 */
class FindBomByName
{
    /** Enough to hold every BOM a name search can return in practice. */
    private const LIMIT = 100;

    /** @var array<string, array{id: int, name: string}|null> */
    private array $found = [];

    public function __construct(private readonly LookupSource $lookups) {}

    /**
     * @return array{id: int, name: string}|null
     *
     * @throws EsbException
     */
    public function find(string $name): ?array
    {
        $key = self::key($name);

        if ($key === '') {
            return null;
        }

        if (array_key_exists($key, $this->found)) {
            return $this->found[$key];
        }

        $page = $this->lookups->lookup(
            LookupKind::BillsOfMaterial,
            new LookupQuery(search: trim($name), limit: self::LIMIT),
        );

        $exact = [];

        foreach ($page->options as $option) {
            if (self::key($option->label) === $key && ctype_digit($option->value)) {
                $exact[] = ['id' => (int) $option->value, 'name' => $option->label];
            }
        }

        return $this->found[$key] = count($exact) === 1 ? $exact[0] : null;
    }

    private static function key(string $name): string
    {
        return mb_strtoupper(trim($name));
    }
}
