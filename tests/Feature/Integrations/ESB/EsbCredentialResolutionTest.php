<?php

namespace Tests\Feature\Integrations\ESB;

use App\Integrations\ESB\EsbConnectionResolver;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Models\EsbConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * ESB credentials resolve per host family (ADR-039).
 *
 * The vendor documents a different credential per host: Core takes the login
 * access token, the FnB backend a static token from the project PIC, and the
 * POS host Basic auth. A family with no credential of its own inherits the
 * Core one, which is what every family did before ADR-039 -- so nothing that
 * works today changes until an operator sets a family's own credential.
 */
class EsbCredentialResolutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('esb.environment', 'staging_int');
        config()->set('esb.auth.family', 'core');
        config()->set('esb.auth.mechanism', 'login');
        config()->set('esb.auth.static_token', null);
        config()->set('esb.auth.username', 'env-user');
        config()->set('esb.auth.password', 'env-pass');
        config()->set('esb.auth.families', []);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function row(string $family, array $attributes = [], string $connection = 'default'): EsbConnection
    {
        return EsbConnection::query()->create(array_merge([
            'connection' => $connection,
            'family' => $family,
            'environment' => 'staging_int',
            'base_url' => "https://esb.example.test/{$connection}/{$family}",
            'auth_mechanism' => null,
            'credentials' => null,
            'is_active' => true,
        ], $attributes));
    }

    private function resolver(string $connection = 'default'): EsbConnectionResolver
    {
        return app(EsbConnectionResolver::class)->forConnection($connection);
    }

    #[Test]
    public function core_resolves_as_before(): void
    {
        $this->row('core', [
            'auth_mechanism' => 'login',
            'credentials' => ['username' => 'row-user', 'password' => 'row-pass'],
        ]);

        $auth = $this->resolver()->auth(EsbFamily::Core);

        $this->assertSame('login', $auth['mechanism']);
        $this->assertSame('row-user', $auth['username']);
        $this->assertSame('row-pass', $auth['password']);
        $this->assertSame('core', $auth['family']);
    }

    #[Test]
    public function auth_without_a_family_is_the_auth_family(): void
    {
        $this->assertSame($this->resolver()->auth(EsbFamily::Core), $this->resolver()->auth());
    }

    #[Test]
    public function a_family_with_no_row_inherits_the_core_credential(): void
    {
        // Regression: before ADR-039 every family was sent the Core credential.
        $auth = $this->resolver()->auth(EsbFamily::FnbBackend);

        $this->assertSame('login', $auth['mechanism']);
        $this->assertSame('env-user', $auth['username']);
        $this->assertSame('env-pass', $auth['password']);
        $this->assertSame('core', $auth['family']);
    }

    #[Test]
    public function a_family_row_with_no_mechanism_inherits_the_core_credential(): void
    {
        // A row that only repoints a base URL.
        $this->row('fnb_backend');

        $this->assertSame('core', $this->resolver()->auth(EsbFamily::FnbBackend)['family']);
    }

    #[Test]
    public function a_family_row_set_to_inherit_inherits_the_core_credential(): void
    {
        $this->row('core', ['auth_mechanism' => 'static_token', 'credentials' => ['static_token' => 'core-token']]);
        $this->row('fnb_backend', ['auth_mechanism' => 'inherit']);

        $auth = $this->resolver()->auth(EsbFamily::FnbBackend);

        $this->assertSame('static_token', $auth['mechanism']);
        $this->assertSame('core-token', $auth['static_token']);
        $this->assertSame('core', $auth['family']);
    }

    #[Test]
    public function a_family_with_its_own_static_token_uses_it_not_the_core_one(): void
    {
        $this->row('core', ['auth_mechanism' => 'static_token', 'credentials' => ['static_token' => 'core-token']]);
        $this->row('fnb_backend', ['auth_mechanism' => 'static_token', 'credentials' => ['static_token' => 'fnb-token']]);

        $auth = $this->resolver()->auth(EsbFamily::FnbBackend);

        $this->assertSame('static_token', $auth['mechanism']);
        $this->assertSame('fnb-token', $auth['static_token']);
        $this->assertSame('fnb_backend', $auth['family']);
        $this->assertSame('core-token', $this->resolver()->auth(EsbFamily::Core)['static_token']);
    }

    #[Test]
    public function the_pos_family_can_use_basic_auth(): void
    {
        $this->row('pos', ['auth_mechanism' => 'basic', 'credentials' => ['username' => 'backend', 'password' => 's3cret']]);

        $auth = $this->resolver()->auth(EsbFamily::Pos);

        $this->assertSame('basic', $auth['mechanism']);
        $this->assertSame('backend', $auth['username']);
        $this->assertSame('s3cret', $auth['password']);
        $this->assertNull($auth['static_token']);
        $this->assertSame('pos', $auth['family']);
    }

    #[Test]
    public function the_default_connection_takes_a_family_credential_from_configuration(): void
    {
        config()->set('esb.auth.families.fnb_backend', [
            'mechanism' => 'static_token',
            'static_token' => 'env-fnb-token',
            'username' => null,
            'password' => null,
        ]);

        $auth = $this->resolver()->auth(EsbFamily::FnbBackend);

        $this->assertSame('static_token', $auth['mechanism']);
        $this->assertSame('env-fnb-token', $auth['static_token']);
        $this->assertSame('fnb_backend', $auth['family']);
    }

    #[Test]
    public function a_family_row_outranks_configuration_field_by_field(): void
    {
        config()->set('esb.auth.families.fnb_backend', [
            'mechanism' => 'static_token',
            'static_token' => 'env-fnb-token',
        ]);
        // The row picks the mechanism but stores no token: configuration
        // still supplies the token, as ADR-018 does for Core.
        $this->row('fnb_backend', ['auth_mechanism' => 'static_token']);

        $this->assertSame('env-fnb-token', $this->resolver()->auth(EsbFamily::FnbBackend)['static_token']);

        EsbConnection::query()->where('family', 'fnb_backend')->firstOrFail()->update([
            'credentials' => ['static_token' => 'row-fnb-token'],
        ]);

        $this->assertSame('row-fnb-token', $this->resolver()->auth(EsbFamily::FnbBackend)['static_token']);
    }

    #[Test]
    public function a_named_connection_inherits_its_own_core_credential_never_the_default_one(): void
    {
        $this->row('core', ['auth_mechanism' => 'static_token', 'credentials' => ['static_token' => 'default-token']]);
        $this->row('core', ['auth_mechanism' => 'static_token', 'credentials' => ['static_token' => 'db2-token']], 'db2');
        $this->row('fnb_backend', ['auth_mechanism' => 'inherit'], 'db2');
        config()->set('esb.auth.families.fnb_backend', ['mechanism' => 'static_token', 'static_token' => 'env-fnb-token']);

        $auth = $this->resolver('db2')->auth(EsbFamily::FnbBackend);

        $this->assertSame('db2-token', $auth['static_token']);
        $this->assertSame('core', $auth['family']);
    }

    #[Test]
    public function a_named_connection_never_takes_a_family_credential_from_configuration(): void
    {
        $this->row('core', ['auth_mechanism' => 'static_token', 'credentials' => ['static_token' => 'db2-token']], 'db2');
        $this->row('fnb_backend', ['auth_mechanism' => 'static_token'], 'db2');
        config()->set('esb.auth.families.fnb_backend', ['mechanism' => 'static_token', 'static_token' => 'env-fnb-token']);

        $auth = $this->resolver('db2')->auth(EsbFamily::FnbBackend);

        $this->assertSame('static_token', $auth['mechanism']);
        $this->assertNull($auth['static_token']);
        $this->assertSame('fnb_backend', $auth['family']);
    }

    #[Test]
    public function a_family_other_than_the_auth_family_may_not_log_in(): void
    {
        // A second login with the same credential would log the Core session
        // out (ADR-009), so login stays on the auth family's row.
        $this->row('fnb_backend', [
            'auth_mechanism' => 'login',
            'credentials' => ['username' => 'u', 'password' => 'p'],
        ]);

        $this->expectException(EsbConfigurationException::class);
        $this->expectExceptionMessageMatches('/fnb_backend.*login.*ADR-009/s');

        $this->resolver()->auth(EsbFamily::FnbBackend);
    }

    #[Test]
    public function the_auth_family_may_not_inherit(): void
    {
        $this->row('core', ['auth_mechanism' => 'inherit']);

        $this->expectException(EsbConfigurationException::class);
        $this->expectExceptionMessageMatches('/core.*inherit/s');

        $this->resolver()->auth(EsbFamily::Core);
    }

    #[Test]
    public function an_error_never_carries_a_credential(): void
    {
        $this->row('fnb_backend', [
            'auth_mechanism' => 'login',
            'credentials' => ['username' => 'secret-user', 'password' => 'secret-pass'],
        ]);

        try {
            $this->resolver()->auth(EsbFamily::FnbBackend);
            $this->fail('Expected an EsbConfigurationException.');
        } catch (EsbConfigurationException $exception) {
            $this->assertStringNotContainsString('secret-user', $exception->getMessage());
            $this->assertStringNotContainsString('secret-pass', $exception->getMessage());
        }
    }
}
