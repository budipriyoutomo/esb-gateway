<?php

namespace App\Integrations\ESB;

use Illuminate\Contracts\Container\Container;

/**
 * Builds ESB adapters for a named connection (ADR-035).
 *
 * The container bindings in AppServiceProvider stay on the default
 * connection, so every existing controller keeps the behaviour it had. Code
 * that must reach another ESB database -- the transaction sync -- asks for it
 * by name:
 *
 *     $adapters->for('db2')->make(PurchaseRequestSource::class);
 */
final class EsbAdapters
{
    public function __construct(private readonly Container $container) {}

    public function for(string $connection): EsbConnectionScope
    {
        return new EsbConnectionScope(
            $this->container,
            $this->container->make(EsbConnectionResolver::class)->forConnection($connection),
        );
    }

    public function default(): EsbConnectionScope
    {
        return $this->for(EsbConnectionName::DEFAULT);
    }
}
