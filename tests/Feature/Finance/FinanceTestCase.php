<?php

namespace Tests\Feature\Finance;

use App\Authorization\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The shared setup of the finance modules (receipts, intercash): the ESB on
 * staging-int with a static token, no retry delay, and an operator holding
 * esb.invoke.
 */
abstract class FinanceTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->seed(RolePermissionSeeder::class);

        config()->set('esb.environment', 'staging_int');
        config()->set('esb.auth.mechanism', 'static_token');
        config()->set('esb.auth.static_token', 'a-static-api-key');
        config()->set('esb.retry.base_delay_ms', 0);
    }

    protected function operator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::IntegrationOperator->value);

        return $user;
    }

    protected function userWithRole(Role $role, string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        if ($permissions !== []) {
            $user->givePermissionTo(...$permissions);
        }

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    protected static function sentQuery(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        ksort($query);

        return $query;
    }
}
