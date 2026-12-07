<?php

namespace App\Integrations\ESB;

use App\Integrations\ESB\Auth\TokenManager;
use App\Integrations\ESB\Clients\EsbClient;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use LogicException;
use ReflectionClass;
use ReflectionNamedType;

/**
 * One named ESB connection's resolver, token manager, client and adapters
 * (ADR-035).
 *
 * The three are built together so they cannot disagree: the token comes from
 * the same connection's credential that the base URL comes from.
 */
final class EsbConnectionScope
{
    private readonly TokenManager $tokenManager;

    private readonly EsbClient $client;

    public function __construct(
        private readonly Container $container,
        private readonly EsbConnectionResolver $resolver,
    ) {
        $config = $container->make(Config::class);
        $errorClassifier = $container->make(ErrorClassifier::class);

        $this->tokenManager = new TokenManager($config, $resolver, $errorClassifier);
        $this->client = new EsbClient($config, $resolver, $this->tokenManager, $errorClassifier);
    }

    public function name(): string
    {
        return $this->resolver->connection();
    }

    public function resolver(): EsbConnectionResolver
    {
        return $this->resolver;
    }

    public function tokenManager(): TokenManager
    {
        return $this->tokenManager;
    }

    public function client(): EsbClient
    {
        return $this->client;
    }

    /**
     * An adapter (or any class taking `EsbClient $client`) that talks to this
     * connection.
     *
     * Every ESB adapter takes its client as `EsbClient $client`, so the
     * container is handed this connection's client under that name. A class
     * without that parameter, or one that also takes another ESB plumbing
     * class, would silently be built on the default connection -- that is
     * refused rather than guessed at.
     *
     * @template T of object
     *
     * @param  class-string<T>  $abstract
     * @return T
     */
    public function make(string $abstract): object
    {
        $instance = $this->container->make($abstract, ['client' => $this->client]);

        $this->assertBuiltOnThisConnection($instance);

        /** @var T $instance */
        return $instance;
    }

    private function assertBuiltOnThisConnection(object $instance): void
    {
        $constructor = (new ReflectionClass($instance))->getConstructor();
        $takesClient = false;

        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

            if ($typeName === EsbClient::class && $parameter->getName() === 'client') {
                $takesClient = true;

                continue;
            }

            if (in_array($typeName, [EsbClient::class, EsbConnectionResolver::class, TokenManager::class], true)) {
                throw new LogicException(sprintf(
                    '%s takes %s $%s, which would be resolved on the default ESB connection. '
                    .'Only classes whose single ESB dependency is "EsbClient $client" can be made for a named connection.',
                    $instance::class,
                    $typeName,
                    $parameter->getName(),
                ));
            }
        }

        if (! $takesClient) {
            throw new LogicException(sprintf(
                '%s does not take "EsbClient $client", so it cannot be bound to the "%s" ESB connection.',
                $instance::class,
                $this->name(),
            ));
        }
    }
}
