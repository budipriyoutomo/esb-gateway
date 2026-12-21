<?php

namespace Tests\Feature\Integrations\ESB;

use App\Integrations\Contracts\PurchaseRequestSource;
use App\Integrations\ESB\Auth\TokenManager;
use App\Integrations\ESB\Clients\EsbClient;
use App\Integrations\ESB\Clients\PurchaseRequestClient;
use App\Integrations\ESB\EsbAdapters;
use App\Integrations\ESB\EsbConnectionResolver;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Mappers\PurchaseRequestMapper;
use App\Models\EsbConnection;
use App\Models\IntegrationLog;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Named ESB connections (ADR-035).
 *
 * The gateway used to know exactly one ESB credential. Syncing transactions
 * from one ESB database to another needs two at once, so a connection now has
 * a name. "default" is the connection every existing module uses, and it must
 * behave exactly as before. Any other name exists only as esb_connections rows
 * and never falls back to the environment: a call meant for DB 2 that quietly
 * went to DB 1 would write transactions into the wrong company.
 */
class NamedEsbConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const DB2_CORE = 'https://esb.example.test/db2-core';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config()->set('esb.environment', 'staging_int');
        config()->set('esb.auth.mechanism', 'static_token');
        config()->set('esb.auth.static_token', 'token-db1');
        config()->set('esb.retry.base_delay_ms', 0);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function db2Row(array $overrides = []): EsbConnection
    {
        return EsbConnection::query()->create(array_merge([
            'connection' => 'db2',
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => self::DB2_CORE,
            'auth_mechanism' => 'static_token',
            'credentials' => ['static_token' => 'token-db2'],
            'is_active' => true,
        ], $overrides));
    }

    private function db2(): EsbConnectionResolver
    {
        return app(EsbConnectionResolver::class)->forConnection('db2');
    }

    /**
     * @return array<string, mixed>
     */
    private function okEnvelope(): array
    {
        return ['code' => 'EC03100000', 'message' => 'OK', 'status' => 'ok', 'result' => []];
    }

    // ------------------------------------------------------------- schema

    #[Test]
    public function an_existing_row_belongs_to_the_default_connection(): void
    {
        $row = EsbConnection::query()->create([
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => 'https://esb.example.test/core',
            'auth_mechanism' => 'static_token',
            'is_active' => true,
        ]);

        $this->assertSame('default', $row->fresh()?->connection);
    }

    #[Test]
    public function two_connections_may_each_hold_a_row_for_the_same_family_and_environment(): void
    {
        EsbConnection::query()->create([
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => 'https://esb.example.test/core',
            'is_active' => true,
        ]);
        $this->db2Row();

        $this->assertDatabaseCount('esb_connections', 2);
    }

    #[Test]
    public function one_connection_holds_at_most_one_row_per_family_and_environment(): void
    {
        $this->db2Row();

        $this->expectException(QueryException::class);

        $this->db2Row(['base_url' => 'https://esb.example.test/other']);
    }

    // ----------------------------------------------------------- resolver

    #[Test]
    public function the_default_connection_still_resolves_from_configuration(): void
    {
        $this->db2Row();

        $resolver = app(EsbConnectionResolver::class);

        $this->assertSame('default', $resolver->connection());
        $this->assertSame('https://stg7.esb.co.id/core-int', $resolver->resolve(EsbFamily::Core));
        $this->assertSame('token-db1', $resolver->auth()['static_token']);
    }

    #[Test]
    public function a_named_connection_resolves_its_own_base_url_and_credential(): void
    {
        $this->db2Row();

        $this->assertSame('db2', $this->db2()->connection());
        $this->assertSame(self::DB2_CORE, $this->db2()->resolve(EsbFamily::Core));
        $this->assertSame('token-db2', $this->db2()->auth()['static_token']);
        $this->assertSame('database', $this->db2()->source(EsbFamily::Core));
    }

    #[Test]
    public function a_named_connection_without_a_row_for_a_family_does_not_fall_back_to_configuration(): void
    {
        $this->db2Row();

        // FnB backend has a configured host, but db2 never said where its own
        // is. Sending a DB 2 call to the default host would reach DB 1.
        $this->assertSame('none', $this->db2()->source(EsbFamily::FnbBackend));

        $this->expectException(EsbConfigurationException::class);

        $this->db2()->resolve(EsbFamily::FnbBackend);
    }

    #[Test]
    public function an_inactive_named_connection_is_refused(): void
    {
        $this->db2Row(['is_active' => false]);

        $this->assertTrue($this->db2()->isDisabled(EsbFamily::Core));
        $this->assertSame('disabled', $this->db2()->source(EsbFamily::Core));

        $this->expectException(EsbConfigurationException::class);

        $this->db2()->resolve(EsbFamily::Core);
    }

    #[Test]
    public function a_named_connection_never_borrows_the_configured_credential(): void
    {
        $this->db2Row(['credentials' => null]);

        $auth = $this->db2()->auth();

        $this->assertNull($auth['static_token']);
        $this->assertNull($auth['username']);
        $this->assertNull($auth['password']);
    }

    #[Test]
    public function a_named_connection_ignores_the_environment_override(): void
    {
        config()->set('esb.overrides.core', 'https://esb.example.test/override');

        $this->expectException(EsbConfigurationException::class);

        $this->db2()->resolve(EsbFamily::Core);
    }

    #[Test]
    public function a_named_connection_ignores_rows_of_the_default_connection(): void
    {
        EsbConnection::query()->create([
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => 'https://esb.example.test/default-row',
            'auth_mechanism' => 'static_token',
            'credentials' => ['static_token' => 'token-default-row'],
            'is_active' => true,
        ]);

        $this->assertNull($this->db2()->rowFor(EsbFamily::Core));
        $this->assertNull($this->db2()->auth()['static_token']);
    }

    #[Test]
    public function the_default_connection_ignores_rows_of_a_named_connection(): void
    {
        $this->db2Row();

        $resolver = app(EsbConnectionResolver::class);

        $this->assertNull($resolver->rowFor(EsbFamily::Core));
        $this->assertSame('config', $resolver->source(EsbFamily::Core));
    }

    #[Test]
    public function a_connection_name_must_be_a_simple_slug(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(EsbConnectionResolver::class)->forConnection('DB 2; drop');
    }

    #[Test]
    public function the_known_connections_are_listed_with_default_first(): void
    {
        $this->db2Row();
        $this->db2Row(['connection' => 'archive']);
        // A row recorded for another environment is not a connection here.
        $this->db2Row(['connection' => 'elsewhere', 'environment' => 'production']);

        $this->assertSame(['default', 'archive', 'db2'], app(EsbConnectionResolver::class)->connectionNames());
    }

    // -------------------------------------------------------------- token

    #[Test]
    public function the_default_token_cache_key_is_unchanged(): void
    {
        config()->set('esb.auth.mechanism', 'login');

        app(TokenManager::class)->storeTokens('access-default', 'refresh-default', 3600);

        // Changing this key on deploy would throw away every cached session
        // and force a fresh login, which logs out any other session using the
        // same credential (ADR-009).
        $this->assertSame('access-default', Cache::get('esb:token:staging_int')['access'] ?? null);
    }

    #[Test]
    public function a_named_connection_caches_its_token_separately(): void
    {
        $default = app(EsbAdapters::class)->for('default')->tokenManager();
        $db2 = app(EsbAdapters::class)->for('db2')->tokenManager();

        $default->storeTokens('access-default', null, 3600);
        $db2->storeTokens('access-db2', null, 3600);

        $this->assertSame('access-default', Cache::get('esb:token:staging_int')['access'] ?? null);
        $this->assertSame('access-db2', Cache::get('esb:token:db2:staging_int')['access'] ?? null);

        $db2->forget();

        $this->assertNull(Cache::get('esb:token:db2:staging_int'));
        $this->assertNotNull(Cache::get('esb:token:staging_int'));
    }

    #[Test]
    public function a_named_connection_sends_its_own_token(): void
    {
        $this->db2Row();

        $this->assertSame('token-db2', app(EsbAdapters::class)->for('db2')->tokenManager()->token());
        $this->assertSame('token-db1', app(TokenManager::class)->token());
    }

    #[Test]
    public function a_named_connection_logs_in_with_its_own_credential(): void
    {
        $this->db2Row(['auth_mechanism' => 'login', 'credentials' => ['username' => 'db2-user', 'password' => 'db2-pass']]);

        Http::fake([self::DB2_CORE.'/auth/login' => Http::response([
            ...$this->okEnvelope(),
            'result' => ['accessToken' => 'access-db2', 'refreshToken' => 'refresh-db2'],
        ])]);

        $this->assertSame('access-db2', app(EsbAdapters::class)->for('db2')->tokenManager()->token());

        Http::assertSent(fn (Request $request): bool => $request->url() === self::DB2_CORE.'/auth/login'
            && $request['username'] === 'db2-user');
    }

    // ------------------------------------------------------------- client

    #[Test]
    public function a_named_client_reaches_its_own_host_with_its_own_token_and_records_the_connection(): void
    {
        $this->db2Row();

        Http::fake(['*' => Http::response($this->okEnvelope())]);

        app(EsbAdapters::class)->for('db2')->client()->get(EsbFamily::Core, '/product/list', operation: 'test.read');

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::DB2_CORE.'/product/list')
            && $request->hasHeader('Authorization', 'Bearer token-db2'));

        $this->assertSame('db2', IntegrationLog::query()->sole()->connection);
    }

    #[Test]
    public function the_default_client_records_the_default_connection(): void
    {
        Http::fake(['*' => Http::response($this->okEnvelope())]);

        app(EsbClient::class)->get(EsbFamily::Core, '/product/list', operation: 'test.read');

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer token-db1'));
        $this->assertSame('default', IntegrationLog::query()->sole()->connection);
    }

    #[Test]
    public function a_named_client_refuses_to_send_when_its_connection_is_missing(): void
    {
        Http::fake();

        try {
            app(EsbAdapters::class)->for('db2')->client()->get(EsbFamily::Core, '/product/list');
            $this->fail('A call on a connection with no rows must not be sent.');
        } catch (EsbConfigurationException) {
            Http::assertNothingSent();
        }
    }

    // ------------------------------------------------------------ adapters

    #[Test]
    public function an_adapter_can_be_made_for_a_named_connection(): void
    {
        $this->db2Row();

        Http::fake(['*' => Http::response($this->okEnvelope())]);

        $adapter = app(EsbAdapters::class)->for('db2')->make(PurchaseRequestSource::class);

        $this->assertInstanceOf(PurchaseRequestClient::class, $adapter);

        $adapter->listBranches();

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::DB2_CORE)
            && $request->hasHeader('Authorization', 'Bearer token-db2'));
    }

    #[Test]
    public function the_existing_container_binding_still_uses_the_default_connection(): void
    {
        $this->db2Row();

        Http::fake(['*' => Http::response($this->okEnvelope())]);

        app(PurchaseRequestSource::class)->listBranches();

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://stg7.esb.co.id/core-int')
            && $request->hasHeader('Authorization', 'Bearer token-db1'));
    }

    #[Test]
    public function a_class_that_does_not_take_an_esb_client_cannot_be_made_for_a_connection(): void
    {
        // A class with no EsbClient $client parameter would silently be built
        // on the default connection, which is exactly the mistake this
        // factory exists to prevent.
        $this->expectException(LogicException::class);

        app(EsbAdapters::class)->for('db2')->make(PurchaseRequestMapper::class);
    }

    #[Test]
    public function a_named_connection_sends_each_family_its_own_credential(): void
    {
        // ADR-039: token 1 and token 2 of ADR-035 can differ per family.
        $this->db2Row();
        $this->db2Row([
            'family' => 'fnb_backend',
            'base_url' => 'https://esb.example.test/db2-fnb',
            'credentials' => ['static_token' => 'fnb-db2'],
        ]);
        config()->set('esb.auth.families.fnb_backend', ['mechanism' => 'static_token', 'static_token' => 'fnb-env']);
        Http::fake(['*' => Http::response($this->okEnvelope())]);

        $client = app(EsbAdapters::class)->for('db2')->client();
        $client->get(EsbFamily::Core, '/product/list');
        $client->get(EsbFamily::FnbBackend, '/corev1/master/get-menu-category');

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::DB2_CORE)
            && $request->hasHeader('Authorization', 'Bearer token-db2'));
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://esb.example.test/db2-fnb')
            && $request->hasHeader('Authorization', 'Bearer fnb-db2'));
    }
}
