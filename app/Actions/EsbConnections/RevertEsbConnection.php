<?php

namespace App\Actions\EsbConnections;

use App\Audit\AuditAction;
use App\Integrations\ESB\EsbAdapters;
use App\Integrations\ESB\EsbConnectionName;
use App\Integrations\ESB\EsbFamily;
use App\Models\AuditLog;
use App\Models\EsbConnection;
use Illuminate\Support\Facades\DB;

/**
 * Drop the runtime override for one ESB family, handing it back to
 * config/esb.php (ADR-018).
 *
 * This is the way out of a bad edit that does not need a deploy, so it is
 * audited as carefully as the edit itself.
 *
 * For a named connection (ADR-035) there is no configuration to hand back to:
 * removing the row simply means that connection no longer reaches the family.
 */
class RevertEsbConnection
{
    public function __construct(private readonly EsbAdapters $adapters) {}

    public function handle(
        EsbFamily $family,
        string $environment,
        string $connectionName = EsbConnectionName::DEFAULT,
    ): bool {
        EsbConnectionName::assertValid($connectionName);

        $connection = EsbConnection::query()
            ->where('connection', $connectionName)
            ->where('family', $family->value)
            ->where('environment', $environment)
            ->first();

        if ($connection === null) {
            return false;
        }

        $hadCredential = $connection->hasCredential();

        return DB::transaction(function () use ($connection, $family, $environment, $hadCredential, $connectionName): bool {
            AuditLog::record(
                action: AuditAction::EsbConnectionReverted,
                metadata: [
                    'connection' => $connectionName,
                    'family' => $family->value,
                    'environment' => $environment,
                    'had_credential' => $hadCredential,
                ],
            );

            $connection->delete();

            $scope = $this->adapters->for($connectionName);

            if ($hadCredential && $family === $scope->resolver()->authFamily()) {
                // Configuration may supply a different credential than the row
                // did, so a token minted from the row must not outlive it.
                // Only the auth family's login session is cached (ADR-039).
                $scope->tokenManager()->forget();
            }

            return true;
        });
    }
}
