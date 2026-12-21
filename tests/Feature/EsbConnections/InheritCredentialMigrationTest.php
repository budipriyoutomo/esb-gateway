<?php

namespace Tests\Feature\EsbConnections;

use App\Models\EsbConnection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Deploying ADR-039 must not change which credential any family is sent.
 *
 * Before ADR-039 only the auth family's row (core) was read for credentials;
 * the auth_mechanism and credentials of every other row were stored but
 * ignored, so those families were sent the Core credential. Once they are
 * read, a stale value would change that. The migration turns them into
 * "inherit", which is exactly the old behavior.
 */
class InheritCredentialMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_21_090000_set_non_auth_family_esb_connections_to_inherit.php';

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function row(string $family, string $connection, array $attributes): EsbConnection
    {
        return EsbConnection::query()->create(array_merge([
            'connection' => $connection,
            'family' => $family,
            'environment' => 'staging_int',
            'base_url' => "https://esb.example.test/{$connection}/{$family}",
            'is_active' => true,
        ], $attributes));
    }

    private function migrate(): void
    {
        /** @var Migration $migration */
        $migration = require base_path(self::MIGRATION);

        $migration->up();
    }

    #[Test]
    public function every_non_core_row_becomes_inherit_and_loses_its_ignored_credential(): void
    {
        $fnb = $this->row('fnb_backend', 'default', [
            'auth_mechanism' => 'static_token',
            'credentials' => ['static_token' => 'stale'],
        ]);
        $pos = $this->row('pos', 'default', [
            'auth_mechanism' => 'login',
            'credentials' => ['username' => 'u', 'password' => 'p'],
        ]);
        $namedFnb = $this->row('fnb_backend', 'db2', ['auth_mechanism' => 'static_token', 'credentials' => null]);

        $this->migrate();

        foreach ([$fnb, $pos, $namedFnb] as $row) {
            $row->refresh();
            $this->assertSame('inherit', $row->auth_mechanism, $row->family.'@'.$row->connection);
            $this->assertFalse($row->hasCredential(), $row->family.'@'.$row->connection);
        }
    }

    #[Test]
    public function core_rows_are_left_alone(): void
    {
        $core = $this->row('core', 'default', [
            'auth_mechanism' => 'login',
            'credentials' => ['username' => 'u', 'password' => 'p'],
        ]);
        $namedCore = $this->row('core', 'db2', [
            'auth_mechanism' => 'static_token',
            'credentials' => ['static_token' => 'db2-token'],
        ]);

        $this->migrate();

        $this->assertSame('login', $core->refresh()->auth_mechanism);
        $this->assertSame('u', $core->username());
        $this->assertSame('static_token', $namedCore->refresh()->auth_mechanism);
        $this->assertSame('db2-token', $namedCore->staticToken());
    }
}
