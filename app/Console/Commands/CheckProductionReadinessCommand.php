<?php

namespace App\Console\Commands;

use App\Integrations\ESB\Auth\EsbAuthMechanism;
use App\Integrations\ESB\EsbConnectionResolver;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Turns the pre-production checklist in docs/10-security.md into something a
 * deploy can run.
 *
 * A checklist nobody executes is a checklist that gets skipped on the release
 * that needed it. Run this as a deployment step, and locally before a release
 * as a dry run.
 *
 * Checks that are correct-for-local are skipped outside production, so running
 * it on a developer machine does not produce noise nobody reads.
 */
class CheckProductionReadinessCommand extends Command
{
    protected $signature = 'app:check-production-readiness';

    protected $description = 'Verify the security and configuration checklist before a release';

    /**
     * @var list<string>
     */
    private array $problems = [];

    /**
     * @var list<string>
     */
    private array $warnings = [];

    public function handle(): int
    {
        $isProduction = config('app.env') === 'production';

        if ($isProduction) {
            $this->checkProductionOnlySettings();
        }

        $this->checkApplicationKey();
        $this->checkEsbCredentials($isProduction);
        $this->checkFamilyCredentials($isProduction);
        $this->checkEsbEnvironmentMatchesApp($isProduction);
        $this->checkEffectiveConnections($isProduction);

        foreach ($this->warnings as $warning) {
            $this->warn('WARN  '.$warning);
        }

        if ($this->problems === []) {
            $this->info(sprintf(
                'Production readiness: OK (%d warning%s).',
                count($this->warnings),
                count($this->warnings) === 1 ? '' : 's',
            ));

            return self::SUCCESS;
        }

        foreach ($this->problems as $problem) {
            $this->error('FAIL  '.$problem);
        }

        $this->newLine();
        $this->error(sprintf('Production readiness: %d problem(s) found.', count($this->problems)));

        return self::FAILURE;
    }

    private function checkProductionOnlySettings(): void
    {
        if (config('app.debug') === true) {
            $this->problems[] = 'APP_DEBUG is enabled. Stack traces would expose configuration and query detail.';
        }

        $appUrl = (string) config('app.url');

        if (! Str::startsWith($appUrl, 'https://')) {
            $this->problems[] = 'APP_URL is not HTTPS. Sessions and ESB-derived data would travel in clear text.';
        }

        if (config('session.secure') !== true) {
            $this->problems[] = 'SESSION_SECURE_COOKIE is not enabled. The session cookie would be sent over plain HTTP.';
        }

        if (config('session.http_only') !== true) {
            $this->problems[] = 'Session cookies are readable by JavaScript. Set http_only.';
        }

        if (config('session.same_site') === null) {
            $this->problems[] = 'Session same_site is unset, which leaves CSRF protection weaker than it needs to be.';
        }
    }

    private function checkApplicationKey(): void
    {
        $key = config('app.key');

        if (! is_string($key) || trim($key) === '') {
            $this->problems[] = 'APP_KEY is not set. Encrypted cookies and cached ESB tokens cannot be protected.';
        }
    }

    /**
     * Credentials are environment-specific, so a dry run on a machine that has
     * none cannot tell you whether production has them. Outside production
     * these are warnings: failing here would make the command useless locally,
     * and a check nobody runs protects nothing.
     */
    private function checkEsbCredentials(bool $isProduction): void
    {
        $report = $isProduction
            ? function (string $message): void {
                $this->problems[] = $message;
            }
        : function (string $message): void {
            $this->warnings[] = $message;
        };

        $mechanism = config('esb.auth.mechanism');

        if ($mechanism === 'static_token') {
            if (! $this->filled(config('esb.auth.static_token'))) {
                $report('ESB_AUTH_MECHANISM is "static_token" but ESB_STATIC_TOKEN is empty.');
            }

            return;
        }

        if ($mechanism === 'login') {
            if (! $this->filled(config('esb.auth.username'))) {
                $report('ESB_AUTH_MECHANISM is "login" but ESB_USERNAME is empty.');
            }

            if (! $this->filled(config('esb.auth.password'))) {
                $report('ESB_AUTH_MECHANISM is "login" but ESB_PASSWORD is empty.');
            }

            // No "prefer a static key" advice any more: the vendor documents
            // that every Core endpoint takes a Login API token (ADR-039).

            return;
        }

        // An unrecognised mechanism is a config error regardless of
        // environment -- nothing would work anywhere.
        $this->problems[] = sprintf(
            'ESB_AUTH_MECHANISM is "%s". Expected "static_token" or "login".',
            is_scalar($mechanism) ? (string) $mechanism : gettype($mechanism),
        );
    }

    /**
     * Each family's own credential, on every connection (ADR-039).
     *
     * checkEsbCredentials() reads the default connection's core settings from
     * the environment. This one reads what each family is actually sent: a
     * row on the connections screen, configuration, or core's credential for
     * a family that inherits it. Only families with a base URL in the
     * configured environment are checked: nothing is sent to the others.
     *
     * A setting no call can use is a problem everywhere. A credential that is
     * merely missing follows checkEsbCredentials(): a problem in production,
     * a warning elsewhere.
     */
    private function checkFamilyCredentials(bool $isProduction): void
    {
        $default = app(EsbConnectionResolver::class);

        foreach ($default->connectionNames() as $name) {
            $resolver = $default->forConnection($name);

            foreach (EsbFamily::cases() as $family) {
                // The default connection's core credential from the
                // environment is checkEsbCredentials()'s job; only the
                // vendor's login-only note is added here.
                $fromEnvironment = $resolver->isDefault() && $family === $resolver->authFamily()
                    && $resolver->connectionFor($family) === null;

                $this->checkFamilyCredential($resolver, $family, $isProduction, reportMissing: ! $fromEnvironment);
            }
        }
    }

    private function checkFamilyCredential(EsbConnectionResolver $resolver, EsbFamily $family, bool $isProduction, bool $reportMissing = true): void
    {
        try {
            $resolver->resolve($family);
        } catch (EsbConfigurationException) {
            return;
        }

        $where = $resolver->isDefault()
            ? sprintf('The %s ESB credential', $family->value)
            : sprintf('The %s ESB credential of the "%s" connection', $family->value, $resolver->connection());

        try {
            $auth = $resolver->auth($family);
        } catch (EsbConfigurationException $exception) {
            $this->problems[] = $exception->getMessage();

            return;
        }

        // An inherited credential is the auth family's, checked on its own.
        if ($auth['family'] !== $family->value) {
            return;
        }

        $missing = match ($auth['mechanism']) {
            EsbAuthMechanism::StaticToken->value => $this->filled($auth['static_token'])
                ? null
                : $this->credentialName($resolver, $family, ['STATIC_TOKEN']),
            EsbAuthMechanism::Login->value, EsbAuthMechanism::Basic->value => $this->filled($auth['username']) && $this->filled($auth['password'])
                ? null
                : $this->credentialName($resolver, $family, ['USERNAME', 'PASSWORD']),
            default => null,
        };

        if ($missing !== null && $reportMissing) {
            $message = sprintf('%s is "%s" but %s is not set.', $where, $auth['mechanism'], $missing);

            if ($isProduction) {
                $this->problems[] = $message;
            } else {
                $this->warnings[] = $message;
            }
        }

        if ($family === $resolver->authFamily() && $auth['mechanism'] === EsbAuthMechanism::StaticToken->value) {
            $this->warnings[] = sprintf(
                '%s is a static token, but the vendor documents that every Core endpoint takes an access token '
                .'from the Login API, and a static token was refused on staging (ADR-039). Confirm it works, or switch to login.',
                $where,
            );
        }
    }

    /**
     * Where an operator sets a missing credential.
     *
     * @param  list<string>  $fields
     */
    private function credentialName(EsbConnectionResolver $resolver, EsbFamily $family, array $fields): string
    {
        if (! $resolver->isDefault()) {
            return 'its credential on the ESB connections screen';
        }

        $prefix = $family === $resolver->authFamily() ? 'ESB_' : 'ESB_AUTH_'.strtoupper($family->value).'_';

        return implode(' or ', array_map(static fn (string $field): string => $prefix.$field, $fields))
            .' (or its row on the ESB connections screen)';
    }

    /**
     * The environment selector is not the only way to reach production.
     *
     * ADR-018 made connections editable, and an ESB_BASE_URL_* override was
     * always there. Either can point a staging install at a production host
     * while ESB_ENV still reads "staging_int", so the check that matters most
     * has to run against the effective base URL, not the selector alone.
     */
    private function checkEffectiveConnections(bool $isProduction): void
    {
        if ($isProduction) {
            return;
        }

        $default = app(EsbConnectionResolver::class);

        // Every named connection too (ADR-035): a sync writes into whatever
        // database its connection reaches, so a named connection pointing at
        // production is the same hole as the default one doing so.
        foreach ($default->connectionNames() as $name) {
            $this->checkConnectionIsNotProduction($default->forConnection($name));
        }
    }

    private function checkConnectionIsNotProduction(EsbConnectionResolver $resolver): void
    {
        foreach (EsbFamily::cases() as $family) {
            $productionUrl = $this->config("esb.families.{$family->value}.production");

            if ($productionUrl === null) {
                continue;
            }

            try {
                $effective = $resolver->resolve($family);
            } catch (EsbConfigurationException) {
                // Nothing resolves for this family here, so nothing can reach
                // production through it.
                continue;
            }

            if (rtrim($effective, '/') !== rtrim($productionUrl, '/')) {
                continue;
            }

            $this->problems[] = sprintf(
                'APP_ENV is "%s" but the effective "%s" connection%s is the production ESB (%s), '
                .'set by %s. This install would write to real ERP data.',
                (string) config('app.env'),
                $family->value,
                $resolver->isDefault() ? '' : sprintf(' of the "%s" ESB connection', $resolver->connection()),
                $effective,
                match ($resolver->source($family)) {
                    'database' => 'an esb_connections row',
                    'override' => 'an ESB_BASE_URL_* override',
                    default => 'config/esb.php',
                },
            );
        }
    }

    private function config(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function checkEsbEnvironmentMatchesApp(bool $isProduction): void
    {
        $esbEnvironment = (string) config('esb.environment');

        if (! $isProduction && $esbEnvironment === 'production') {
            // The mistake worth catching most. A staging or local install
            // wired to the production ESB writes to real ERP data, and nothing
            // in the application would look wrong until it did.
            $this->problems[] = sprintf(
                'APP_ENV is "%s" but ESB_ENV is the production ESB. This install would write to real ERP data.',
                (string) config('app.env'),
            );

            return;
        }

        if ($isProduction && $esbEnvironment !== 'production') {
            // Harmless to ERP data -- production would just be reading test
            // data -- so say it out loud without blocking the deploy.
            $this->warnings[] = sprintf(
                'APP_ENV is production but ESB_ENV is "%s". Production will read and write test ERP data.',
                $esbEnvironment,
            );
        }
    }

    private function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
