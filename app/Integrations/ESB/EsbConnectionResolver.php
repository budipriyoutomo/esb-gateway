<?php

namespace App\Integrations\ESB;

use App\Integrations\ESB\Auth\EsbAuthMechanism;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Models\EsbConnection;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * The single place that decides which ESB a request actually reaches.
 *
 * ADR-018 makes connections editable, which introduces a second source of
 * truth next to config/esb.php. Two sources that can disagree are exactly what
 * ADR-013 refused this feature over, so precedence is defined once, here, and
 * runs one way only. For the default connection:
 *
 *   1. an active esb_connections row for this family in the configured
 *      environment;
 *   2. the ESB_BASE_URL_* override;
 *   3. the family table in config/esb.php.
 *
 * An inactive row does not fall through to 2 or 3: it switches the family off
 * (ADR-020, superseding the ADR-018 fallback).
 *
 * A named connection other than "default" (ADR-035) has step 1 only. It
 * exists to reach a different ESB database with a different credential, so
 * falling back to the default host or credential would send its calls -- and
 * its writes -- to the wrong database.
 *
 * Nothing ever writes back into configuration. A row for an environment other
 * than the configured one is a record, not a route: it is ignored, so writing
 * down a production connection on a staging install cannot repoint it.
 *
 * Because a database row outranks the environment override, an operator who
 * sets ESB_BASE_URL_CORE and sees no effect would otherwise have nothing to go
 * on. source() exists so the connections screen can show which of the three
 * actually won.
 */
class EsbConnectionResolver
{
    /**
     * @var array<string, EsbConnection|null>
     */
    private array $connections = [];

    private readonly string $connection;

    public function __construct(
        private readonly Config $config,
        private readonly BaseUrlResolver $baseUrlResolver,
        string $connection = EsbConnectionName::DEFAULT,
    ) {
        $this->connection = EsbConnectionName::assertValid($connection);
    }

    /**
     * The same resolver for another named connection (ADR-035).
     */
    public function forConnection(string $connection): self
    {
        return new self($this->config, $this->baseUrlResolver, $connection);
    }

    public function connection(): string
    {
        return $this->connection;
    }

    public function isDefault(): bool
    {
        return $this->connection === EsbConnectionName::DEFAULT;
    }

    /**
     * Every connection with a row in the configured environment, "default"
     * first. "default" is listed even with no rows, because configuration
     * backs it.
     *
     * @return list<string>
     */
    public function connectionNames(): array
    {
        $named = EsbConnection::query()
            ->where('environment', $this->configuredEnvironment()->value)
            ->where('connection', '!=', EsbConnectionName::DEFAULT)
            ->distinct()
            ->orderBy('connection')
            ->pluck('connection')
            ->all();

        return [EsbConnectionName::DEFAULT, ...array_values(array_map('strval', $named))];
    }

    /**
     * The effective base URL for a family.
     *
     * Throws for a family with no documented host, exactly as the
     * configuration resolver does: guessing would send staging traffic at
     * production ERP data.
     */
    public function resolve(EsbFamily $family, ?EsbEnvironment $environment = null): string
    {
        if (! $this->isDefault()) {
            return $this->resolveNamed($family, $environment);
        }

        if ($environment === null) {
            // Switched off on the connections screen (ADR-020). Falling back to
            // configuration here would route traffic at a host the operator
            // just said not to use.
            if ($this->isDisabled($family)) {
                throw new EsbConfigurationException(sprintf(
                    'The %s ESB connection is disabled. Enable it on the ESB connections screen to use it.',
                    $family->value,
                ));
            }

            $connection = $this->connectionFor($family);

            if ($connection !== null) {
                return rtrim($connection->base_url, '/');
            }
        }

        return $this->baseUrlResolver->resolve($family, $environment);
    }

    public function configuredEnvironment(): EsbEnvironment
    {
        return $this->baseUrlResolver->configuredEnvironment();
    }

    /**
     * Which layer supplied the effective base URL.
     *
     * @return 'disabled'|'database'|'override'|'config'|'none'
     */
    public function source(EsbFamily $family): string
    {
        if ($this->isDisabled($family)) {
            return 'disabled';
        }

        if ($this->connectionFor($family) !== null) {
            return 'database';
        }

        if (! $this->isDefault()) {
            return 'none';
        }

        $override = $this->config->get("esb.overrides.{$family->value}");

        if (is_string($override) && $override !== '') {
            return 'override';
        }

        $environment = $this->configuredEnvironment();
        $baseUrl = $this->config->get("esb.families.{$family->value}.{$environment->value}");

        return is_string($baseUrl) && $baseUrl !== '' ? 'config' : 'none';
    }

    /**
     * The active row for a family in the configured environment, if any.
     */
    public function connectionFor(EsbFamily $family): ?EsbConnection
    {
        $row = $this->rowFor($family);

        return $row?->is_active ? $row : null;
    }

    /**
     * This connection's row for a family in the configured environment,
     * active or not.
     */
    public function rowFor(EsbFamily $family): ?EsbConnection
    {
        $environment = $this->configuredEnvironment()->value;
        $key = $family->value.'@'.$environment;

        if (! array_key_exists($key, $this->connections)) {
            $this->connections[$key] = EsbConnection::query()
                ->where('connection', $this->connection)
                ->where('family', $family->value)
                ->where('environment', $environment)
                ->first();
        }

        return $this->connections[$key];
    }

    /**
     * Has an operator switched this family off (ADR-020)?
     */
    public function isDisabled(EsbFamily $family): bool
    {
        $row = $this->rowFor($family);

        return $row !== null && ! $row->is_active;
    }

    /**
     * The effective ESB credential for a host family (ADR-039).
     *
     * The vendor documents a credential per host family, so each family's row
     * carries its own. The auth family (config esb.auth.family, "core") is
     * where /auth/login lives and resolves exactly as before ADR-039. Any
     * other family with no mechanism of its own, or with "inherit", gets the
     * auth family's credential, which is what every family got before; the
     * returned "family" then names the auth family, so a caller can tell an
     * inherited credential (and its shared login session) from a family's own.
     *
     * For the default connection, configuration fills in what a row lacks,
     * each field independently: a row that only repoints a base URL must not
     * blank out a credential that configuration still supplies. A named
     * connection has no configuration to fall back to (ADR-035), so its
     * credential is its own rows' or nothing.
     *
     * Omitting the family means the auth family.
     *
     * @return array{mechanism: string, static_token: string|null, username: string|null, password: string|null, family: string}
     */
    public function auth(?EsbFamily $family = null): array
    {
        $authFamily = $this->authFamily();
        $family ??= $authFamily;

        if ($family === $authFamily) {
            $credential = $this->credentialOf($family, 'esb.auth', EsbAuthMechanism::StaticToken);

            if ($credential['mechanism'] === EsbAuthMechanism::Inherit->value) {
                throw new EsbConfigurationException(sprintf(
                    'The %s ESB credential of the "%s" connection is set to "inherit", but %s is the family '
                    .'every other family inherits from. Set it to "login" or "static_token".',
                    $family->value,
                    $this->connection,
                    $family->value,
                ));
            }

            return $credential;
        }

        $credential = $this->credentialOf($family, "esb.auth.families.{$family->value}", EsbAuthMechanism::Inherit);

        if ($credential['mechanism'] === EsbAuthMechanism::Inherit->value) {
            return $this->auth($authFamily);
        }

        if ($credential['mechanism'] === EsbAuthMechanism::Login->value) {
            throw new EsbConfigurationException(sprintf(
                'The %s ESB credential of the "%s" connection is set to "login", but only %s may log in: '
                .'the ESB allows one session per credential, so a second login would log the %s session out '
                .'(ADR-009). Use "inherit", "static_token" or "basic".',
                $family->value,
                $this->connection,
                $authFamily->value,
                $authFamily->value,
            ));
        }

        return $credential;
    }

    /**
     * One family's own credential: its active row, then (default connection
     * only) configuration under $configKey, field by field.
     *
     * @return array{mechanism: string, static_token: string|null, username: string|null, password: string|null, family: string}
     */
    private function credentialOf(EsbFamily $family, string $configKey, EsbAuthMechanism $fallback): array
    {
        $row = $this->connectionFor($family);
        $configured = fn (string $field): mixed => $this->isDefault()
            ? $this->config->get("{$configKey}.{$field}")
            : null;

        return [
            'mechanism' => $this->firstFilled($row?->auth_mechanism, $configured('mechanism')) ?? $fallback->value,
            'static_token' => $this->firstFilled($row?->staticToken(), $configured('static_token')),
            'username' => $this->firstFilled($row?->username(), $configured('username')),
            'password' => $this->firstFilled($row?->password(), $configured('password')),
            'family' => $family->value,
        ];
    }

    /**
     * A named connection resolves from its own active row and nothing else.
     */
    private function resolveNamed(EsbFamily $family, ?EsbEnvironment $environment): string
    {
        if ($environment !== null && $environment !== $this->configuredEnvironment()) {
            throw new EsbConfigurationException(sprintf(
                'The "%s" ESB connection only exists in the configured environment.',
                $this->connection,
            ));
        }

        if ($this->isDisabled($family)) {
            throw new EsbConfigurationException(sprintf(
                'The %s family of the "%s" ESB connection is disabled. Enable it on the ESB connections screen to use it.',
                $family->value,
                $this->connection,
            ));
        }

        $connection = $this->connectionFor($family);

        if ($connection === null) {
            throw new EsbConfigurationException(sprintf(
                'The "%s" ESB connection has no %s base URL. Add it on the ESB connections screen; '
                .'a named connection never falls back to configuration.',
                $this->connection,
                $family->value,
            ));
        }

        return rtrim($connection->base_url, '/');
    }

    /**
     * Where /auth/login lives, and the family every other family inherits
     * its credential from.
     */
    public function authFamily(): EsbFamily
    {
        $family = $this->config->get('esb.auth.family');

        return (is_string($family) ? EsbFamily::tryFrom($family) : null) ?? EsbFamily::Core;
    }

    private function firstFilled(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }
}
