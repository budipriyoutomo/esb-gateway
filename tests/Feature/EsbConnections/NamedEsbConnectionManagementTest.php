<?php

namespace Tests\Feature\EsbConnections;

use App\Authorization\Role;
use App\Models\AuditLog;
use App\Models\EsbConnection;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Managing named ESB connections on the connections screen (ADR-035).
 *
 * Everything ADR-018 promised for the default connection holds for a named
 * one: credentials are encrypted and write-only, every change is audited, and
 * only esb-connections.manage may make it. On top of that, a named connection
 * never falls back to configuration, so the screen has to say so.
 */
class NamedEsbConnectionManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->seed(RolePermissionSeeder::class);

        config()->set('esb.environment', 'staging_int');
        config()->set('esb.auth.mechanism', 'static_token');
        config()->set('esb.auth.static_token', 'token-db1');
        config()->set('esb.retry.base_delay_ms', 0);
    }

    private function userWithRole(Role $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'connection' => 'db2',
            'base_url' => 'https://esb.example.test/db2-core',
            'auth_mechanism' => 'static_token',
            'static_token' => 'token-db2',
            'is_active' => true,
        ], $overrides);
    }

    // ------------------------------------------------------------- saving

    #[Test]
    public function a_named_connection_can_be_created_through_the_interface(): void
    {
        $this->actingAs($this->userWithRole(Role::ItAdmin))
            ->put(route('esb-connections.update', ['family' => 'core']), $this->payload())
            ->assertRedirect(route('esb-connections.index', ['connection' => 'db2']));

        $row = EsbConnection::query()->sole();

        $this->assertSame('db2', $row->connection);
        $this->assertSame('core', $row->family);
        $this->assertSame('token-db2', $row->staticToken());
    }

    #[Test]
    public function saving_a_named_connection_leaves_the_default_connection_alone(): void
    {
        $admin = $this->userWithRole(Role::ItAdmin);

        $this->actingAs($admin)->put(
            route('esb-connections.update', ['family' => 'core']),
            $this->payload(['connection' => 'default', 'base_url' => 'https://esb.example.test/default', 'static_token' => 'token-default-row']),
        );
        $this->actingAs($admin)->put(route('esb-connections.update', ['family' => 'core']), $this->payload());

        $this->assertDatabaseCount('esb_connections', 2);
        $this->assertSame(
            'https://esb.example.test/default',
            EsbConnection::query()->where('connection', 'default')->sole()->base_url,
        );
    }

    #[Test]
    public function an_update_without_a_connection_still_edits_the_default_connection(): void
    {
        $payload = $this->payload();
        unset($payload['connection']);

        $this->actingAs($this->userWithRole(Role::ItAdmin))
            ->put(route('esb-connections.update', ['family' => 'core']), $payload)
            ->assertRedirect(route('esb-connections.index'));

        $this->assertSame('default', EsbConnection::query()->sole()->connection);
    }

    #[Test]
    public function a_connection_name_must_be_a_simple_slug(): void
    {
        $this->actingAs($this->userWithRole(Role::ItAdmin))
            ->put(route('esb-connections.update', ['family' => 'core']), $this->payload(['connection' => 'DB 2']))
            ->assertSessionHasErrors('connection');

        $this->assertDatabaseCount('esb_connections', 0);
    }

    #[Test]
    public function a_user_without_the_manage_permission_cannot_create_a_named_connection(): void
    {
        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->put(route('esb-connections.update', ['family' => 'core']), $this->payload())
            ->assertForbidden();

        $this->assertDatabaseCount('esb_connections', 0);
    }

    #[Test]
    public function a_blank_credential_keeps_the_one_stored_for_that_connection(): void
    {
        $admin = $this->userWithRole(Role::ItAdmin);

        $this->actingAs($admin)->put(route('esb-connections.update', ['family' => 'core']), $this->payload());
        $this->actingAs($admin)->put(
            route('esb-connections.update', ['family' => 'core']),
            $this->payload(['base_url' => 'https://esb.example.test/db2-moved', 'static_token' => '']),
        );

        $row = EsbConnection::query()->sole();

        $this->assertSame('https://esb.example.test/db2-moved', $row->base_url);
        $this->assertSame('token-db2', $row->staticToken());
    }

    #[Test]
    public function changing_a_named_credential_discards_only_that_connections_token(): void
    {
        Cache::put('esb:token:staging_int', ['access' => 'default-access', 'expires_at' => now()->addHour()->timestamp], 3600);
        Cache::put('esb:token:db2:staging_int', ['access' => 'db2-access', 'expires_at' => now()->addHour()->timestamp], 3600);

        $this->actingAs($this->userWithRole(Role::ItAdmin))
            ->put(route('esb-connections.update', ['family' => 'core']), $this->payload());

        $this->assertNull(Cache::get('esb:token:db2:staging_int'));
        $this->assertNotNull(Cache::get('esb:token:staging_int'));
    }

    #[Test]
    public function the_audit_row_names_the_connection_but_never_the_credential(): void
    {
        $this->actingAs($this->userWithRole(Role::ItAdmin))
            ->put(route('esb-connections.update', ['family' => 'core']), $this->payload());

        $audit = AuditLog::query()->sole();

        $this->assertSame('esb-connection.updated', $audit->action);
        $this->assertSame('db2', $audit->metadata['connection']);
        $this->assertStringNotContainsString('token-db2', $audit->toJson());
    }

    // ----------------------------------------------------------- removing

    #[Test]
    public function removing_a_named_connection_row_deletes_only_that_row(): void
    {
        $admin = $this->userWithRole(Role::ItAdmin);

        $this->actingAs($admin)->put(
            route('esb-connections.update', ['family' => 'core']),
            $this->payload(['connection' => 'default', 'base_url' => 'https://esb.example.test/default']),
        );
        $this->actingAs($admin)->put(route('esb-connections.update', ['family' => 'core']), $this->payload());

        $this->actingAs($admin)
            ->delete(route('esb-connections.destroy', ['family' => 'core']), ['connection' => 'db2'])
            ->assertRedirect(route('esb-connections.index', ['connection' => 'db2']));

        $this->assertSame(['default'], EsbConnection::query()->pluck('connection')->all());
        $this->assertSame('db2', AuditLog::query()->latest('id')->first()?->metadata['connection']);
    }

    // ------------------------------------------------------------- screen

    #[Test]
    public function the_screen_lists_the_known_connections_and_defaults_to_default(): void
    {
        EsbConnection::query()->create([
            'connection' => 'db2',
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => 'https://esb.example.test/db2-core',
            'is_active' => true,
        ]);

        $this->actingAs($this->userWithRole(Role::Viewer))
            ->get(route('esb-connections.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('connection', 'default')
                ->where('connectionNames', ['default', 'db2'])
                ->where('connections.0.family', 'core')
                ->where('connections.0.source', 'config'),
            );
    }

    #[Test]
    public function the_screen_shows_a_named_connection_and_what_it_lacks(): void
    {
        EsbConnection::query()->create([
            'connection' => 'db2',
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => 'https://esb.example.test/db2-core',
            'credentials' => ['static_token' => 'token-db2'],
            'is_active' => true,
        ]);

        $this->actingAs($this->userWithRole(Role::Viewer))
            ->get(route('esb-connections.index', ['connection' => 'db2']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('connection', 'db2')
                ->where('connections.0.family', 'core')
                ->where('connections.0.baseUrl', 'https://esb.example.test/db2-core')
                ->where('connections.0.source', 'database')
                ->where('connections.0.hasCredential', true)
                // No row for voucher: a named connection never borrows the
                // configured host, so the screen must not show one.
                ->where('connections.1.family', 'voucher')
                ->where('connections.1.source', 'none')
                ->where('connections.1.configured', false)
                ->where('connections.1.baseUrl', null)
                // Offered so an operator pointing DB 2 at the same host does
                // not retype it, and never applied without a save.
                ->where('defaultBaseUrls.core', 'https://stg7.esb.co.id/core-int'),
            );
    }

    #[Test]
    public function a_new_connection_name_opens_an_empty_connection(): void
    {
        $this->actingAs($this->userWithRole(Role::Viewer))
            ->get(route('esb-connections.index', ['connection' => 'db3']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('connection', 'db3')
                ->where('connections.0.source', 'none'),
            );
    }

    #[Test]
    public function an_invalid_connection_name_is_not_found(): void
    {
        $this->actingAs($this->userWithRole(Role::Viewer))
            ->get(route('esb-connections.index', ['connection' => 'DB 2']))
            ->assertNotFound();
    }

    #[Test]
    public function a_named_connection_credential_is_never_sent_to_the_browser(): void
    {
        EsbConnection::query()->create([
            'connection' => 'db2',
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => 'https://esb.example.test/db2-core',
            'credentials' => ['static_token' => 'token-db2'],
            'is_active' => true,
        ]);

        $this->actingAs($this->userWithRole(Role::SuperAdmin))
            ->get(route('esb-connections.index', ['connection' => 'db2']))
            ->assertDontSee('token-db2');
    }

    // -------------------------------------------------------------- probe

    #[Test]
    public function a_probe_on_a_named_connection_uses_its_host_and_token(): void
    {
        EsbConnection::query()->create([
            'connection' => 'db2',
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => 'https://esb.example.test/db2-core',
            'credentials' => ['static_token' => 'token-db2'],
            'is_active' => true,
        ]);

        Http::fake(['*' => Http::response(['code' => 'EC03100000', 'message' => 'OK', 'status' => 'ok', 'result' => []])]);

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->post(route('esb-connections.test', ['family' => 'core']), ['connection' => 'db2'])
            ->assertSessionHas('probe.reachable', true)
            ->assertSessionHas('probe.connection', 'db2');

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://esb.example.test/db2-core/product/list')
            && $request->hasHeader('Authorization', 'Bearer token-db2'));
    }

    #[Test]
    public function a_probe_on_a_named_connection_without_a_row_sends_nothing(): void
    {
        Http::fake();

        $this->actingAs($this->userWithRole(Role::IntegrationOperator))
            ->post(route('esb-connections.test', ['family' => 'core']), ['connection' => 'db2'])
            ->assertSessionHas('probe.reachable', false)
            ->assertSessionHas('probe.outcome', 'configuration');

        Http::assertNothingSent();
    }

    // ---------------------------------------------------------- readiness

    #[Test]
    public function a_named_connection_pointing_at_the_production_esb_fails_the_readiness_check(): void
    {
        config()->set('app.env', 'staging');
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

        EsbConnection::query()->create([
            'connection' => 'db2',
            'family' => 'core',
            'environment' => 'staging_int',
            'base_url' => 'https://services.esb.co.id/core',
            'credentials' => ['static_token' => 'token-db2'],
            'is_active' => true,
        ]);

        // The default connection is staging, but a sync would write DB 2's
        // transactions into real ERP data all the same.
        $this->artisan('app:check-production-readiness')
            ->expectsOutputToContain('"db2"')
            ->assertFailed();
    }
}
