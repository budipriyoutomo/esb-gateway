<?php

namespace App\Services;

use App\Integrations\ESB\Auth\EsbAuthMechanism;
use App\Integrations\ESB\EsbAdapters;
use App\Integrations\ESB\EsbConnectionName;
use App\Integrations\ESB\EsbConnectionResolver;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Exceptions\EsbException;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Reports which ESB each family currently reaches, and probes it on request.
 *
 * A connection can now come from a database row, an environment override, or
 * config/esb.php (ADR-018), so every row says which of the three won. A
 * credential is never exposed either way: the most this reports is whether one
 * is stored.
 *
 * Every report is for one named connection (ADR-035), "default" unless asked.
 */
class EsbConnectionInspector
{
    public function __construct(
        private readonly Config $config,
        private readonly EsbAdapters $adapters,
    ) {}

    /**
     * @return list<string>
     */
    public function connectionNames(): array
    {
        return $this->adapters->default()->resolver()->connectionNames();
    }

    /**
     * The default connection's effective base URL per family, offered on a
     * named connection's form so an operator pointing it at the same host
     * does not retype it. Never applied without a save.
     *
     * @return array<string, string|null>
     */
    public function defaultBaseUrls(): array
    {
        $resolver = $this->adapters->default()->resolver();
        $urls = [];

        foreach (EsbFamily::cases() as $family) {
            try {
                $urls[$family->value] = $resolver->resolve($family);
            } catch (EsbConfigurationException) {
                $urls[$family->value] = null;
            }
        }

        return $urls;
    }

    /**
     * One row per base URL family.
     *
     * @return list<array{
     *     family: string,
     *     baseUrl: string|null,
     *     configured: bool,
     *     active: bool,
     *     probeAvailable: bool,
     *     source: string,
     *     authMechanism: string,
     *     authMechanisms: list<string>,
     *     effectiveAuth: array{mechanism: string|null, inherited: bool, error: string|null},
     *     hasCredential: bool,
     *     note: string|null
     * }>
     */
    public function connections(string $connection = EsbConnectionName::DEFAULT): array
    {
        $resolver = $this->adapters->for($connection)->resolver();
        $connections = [];

        foreach (EsbFamily::cases() as $family) {
            $row = $resolver->rowFor($family);

            if ($resolver->isDisabled($family)) {
                $connections[] = [
                    'family' => $family->value,
                    // Kept on screen so switching it back on does not mean
                    // retyping the URL. Nothing is sent to it.
                    'baseUrl' => $row?->base_url,
                    'configured' => false,
                    'active' => false,
                    'probeAvailable' => false,
                    'source' => 'disabled',
                    'authMechanism' => $row->auth_mechanism ?? $this->defaultMechanism($resolver, $family),
                    'authMechanisms' => $this->mechanismsFor($resolver, $family),
                    'effectiveAuth' => $this->effectiveAuth($resolver, $family),
                    'hasCredential' => $row?->hasCredential() ?? false,
                    'note' => 'Disabled. The gateway refuses every call to this family until it is enabled again.',
                ];

                continue;
            }

            $baseUrl = null;
            $note = null;

            try {
                $baseUrl = $resolver->resolve($family);
            } catch (EsbConfigurationException) {
                // The vendor documents no host for this family in the current
                // environment, or a named connection has no row for it.
                // Saying so beats showing a plausible-looking URL nobody
                // confirmed.
                $note = $resolver->isDefault()
                    ? 'No base URL is documented for this family in this environment.'
                    : 'This connection has no base URL for this family, and a named connection never falls back to configuration.';
            }

            $probe = $this->probeFor($family);

            $connections[] = [
                'family' => $family->value,
                'baseUrl' => $baseUrl,
                'configured' => $baseUrl !== null,
                'active' => true,
                'probeAvailable' => $probe !== null,
                // Which layer won. An operator who sets an override and sees
                // no effect needs to be able to find out why without reading
                // the source.
                'source' => $resolver->source($family),
                // The edit form starts from this, so an unrelated edit does not
                // flip a login connection to static_token. A family with no
                // row inherits the Core credential (ADR-039).
                'authMechanism' => $row->auth_mechanism ?? $this->defaultMechanism($resolver, $family),
                // What the edit form may offer: only the auth family logs in,
                // only the others inherit (ADR-039, ADR-009).
                'authMechanisms' => $this->mechanismsFor($resolver, $family),
                'effectiveAuth' => $this->effectiveAuth($resolver, $family),
                'hasCredential' => $row?->hasCredential() ?? false,
                'note' => $note ?? ($probe === null
                    ? 'The vendor documents no health endpoint for this family, so connectivity cannot be probed.'
                    : null),
            ];
        }

        return $connections;
    }

    /**
     * Probe a family's connectivity.
     *
     * `reachable` is null when there is nothing safe to call. An authorization
     * failure still counts as reachable: the ESB answered, so the host is up
     * and the network is fine -- what failed is the gateway credential's
     * privileges. Reporting that as unreachable would send someone to check
     * firewalls instead of ESB user permissions.
     *
     * @return array{reachable: bool|null, outcome: string|null, message: string}
     */
    public function probe(EsbFamily $family, string $connection = EsbConnectionName::DEFAULT): array
    {
        $scope = $this->adapters->for($connection);

        if ($scope->resolver()->isDisabled($family)) {
            return [
                'reachable' => null,
                'outcome' => 'disabled',
                'message' => 'This connection is disabled, so it was not probed.',
            ];
        }

        $probe = $this->probeFor($family);

        if ($probe === null) {
            return [
                'reachable' => null,
                'outcome' => null,
                'message' => 'No connectivity probe is documented for this family.',
            ];
        }

        try {
            $scope->client()->get(
                $family,
                $probe['path'],
                $probe['query'],
                operation: 'connection.probe',
            );
        } catch (EsbConfigurationException $exception) {
            return [
                'reachable' => false,
                'outcome' => 'configuration',
                'message' => $exception->getMessage(),
            ];
        } catch (EsbException $exception) {
            return [
                'reachable' => $this->answeredDespiteFailing($exception),
                'outcome' => $exception->kind(),
                'message' => $exception->safeMessage(),
            ];
        }

        return [
            'reachable' => true,
            'outcome' => null,
            'message' => 'The ERP service responded successfully.',
        ];
    }

    /**
     * Did the ESB answer at all?
     *
     * Anything other than a transport-level failure means it did.
     */
    private function answeredDespiteFailing(EsbException $exception): bool
    {
        return ! in_array($exception->kind(), ['connection', 'timeout'], true);
    }

    /**
     * @return array{path: string, query: array<string, mixed>}|null
     */
    private function probeFor(EsbFamily $family): ?array
    {
        $probe = $this->config->get("esb.probes.{$family->value}");

        if (! is_array($probe) || ! isset($probe['path']) || ! is_string($probe['path'])) {
            return null;
        }

        return [
            'path' => $probe['path'],
            'query' => is_array($probe['query'] ?? null) ? $probe['query'] : [],
        ];
    }

    /**
     * @return list<string>
     */
    private function mechanismsFor(EsbConnectionResolver $resolver, EsbFamily $family): array
    {
        return EsbAuthMechanism::valuesFor(authFamily: $family === $resolver->authFamily());
    }

    private function defaultMechanism(EsbConnectionResolver $resolver, EsbFamily $family): string
    {
        return $family === $resolver->authFamily()
            ? EsbAuthMechanism::StaticToken->value
            : EsbAuthMechanism::Inherit->value;
    }

    /**
     * The credential a family is actually sent (ADR-039): its own, or the
     * auth family's when it inherits. Never the credential itself -- only the
     * mechanism. A family whose stored setting cannot be used says why, so an
     * operator does not learn it from a failed call.
     *
     * @return array{mechanism: string|null, inherited: bool, error: string|null}
     */
    private function effectiveAuth(EsbConnectionResolver $resolver, EsbFamily $family): array
    {
        try {
            $auth = $resolver->auth($family);
        } catch (EsbConfigurationException $exception) {
            return ['mechanism' => null, 'inherited' => false, 'error' => $exception->getMessage()];
        }

        return [
            'mechanism' => $auth['mechanism'],
            'inherited' => $auth['family'] !== $family->value,
            'error' => null,
        ];
    }
}
