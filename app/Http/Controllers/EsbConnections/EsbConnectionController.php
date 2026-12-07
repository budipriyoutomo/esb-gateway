<?php

namespace App\Http\Controllers\EsbConnections;

use App\Actions\EsbConnections\RevertEsbConnection;
use App\Actions\EsbConnections\SaveEsbConnection;
use App\Authorization\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateEsbConnectionRequest;
use App\Integrations\ESB\EsbConnectionName;
use App\Integrations\ESB\EsbConnectionResolver;
use App\Integrations\ESB\EsbFamily;
use App\Services\EsbConnectionInspector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EsbConnectionController extends Controller
{
    public function index(Request $request, EsbConnectionInspector $inspector): Response
    {
        Gate::authorize(Permission::ViewEsbConnections->value);

        $connection = $this->connectionName($request->query('connection'));

        return Inertia::render('esb-connections/index', [
            // Named connections (ADR-035). A name with no rows yet opens an
            // empty connection, which is how a new one is started.
            'connection' => $connection,
            'connectionNames' => $inspector->connectionNames(),
            'connections' => $inspector->connections($connection),
            'defaultBaseUrls' => $connection === EsbConnectionName::DEFAULT ? null : $inspector->defaultBaseUrls(),
            'environment' => config('esb.environment'),
            // The mechanism is useful to an operator. The credential itself
            // never leaves the server (docs/10-security.md).
            'authMechanism' => config('esb.auth.mechanism'),
            'canManage' => Gate::allows(Permission::ManageEsbConnections->value),
        ]);
    }

    /**
     * Repoint one family, or replace its credential (ADR-018).
     *
     * Authorization is on the form request, so an unauthorized submission is
     * refused before validation ever reads the payload.
     */
    public function update(
        UpdateEsbConnectionRequest $request,
        string $family,
        SaveEsbConnection $save,
        EsbConnectionResolver $resolver,
    ): RedirectResponse {
        $connection = $save->handle(
            $this->family($family),
            $resolver->configuredEnvironment()->value,
            $request->connectionAttributes(),
            $request->connectionName(),
        );

        return $this->backToIndex($connection->connection)
            ->with('status', $connection->connection === EsbConnectionName::DEFAULT
                ? sprintf('The %s connection was updated.', $connection->family)
                : sprintf('The %s family of the "%s" connection was updated.', $connection->family, $connection->connection));
    }

    /**
     * Drop the override and hand the family back to configuration.
     */
    public function destroy(
        Request $request,
        string $family,
        RevertEsbConnection $revert,
        EsbConnectionResolver $resolver,
    ): RedirectResponse {
        Gate::authorize(Permission::ManageEsbConnections->value);

        $connection = $this->connectionName($request->input('connection'));

        $reverted = $revert->handle($this->family($family), $resolver->configuredEnvironment()->value, $connection);

        if ($connection !== EsbConnectionName::DEFAULT) {
            return $this->backToIndex($connection)
                ->with('status', $reverted
                    ? sprintf('The %s family was removed from the "%s" connection.', $family, $connection)
                    : sprintf('The "%s" connection had no %s family.', $connection, $family));
        }

        return $this->backToIndex($connection)
            ->with('status', $reverted
                ? sprintf('The %s connection now follows configuration again.', $family)
                : sprintf('The %s connection already followed configuration.', $family));
    }

    private function backToIndex(string $connection): RedirectResponse
    {
        return redirect()->route(
            'esb-connections.index',
            $connection === EsbConnectionName::DEFAULT ? [] : ['connection' => $connection],
        );
    }

    /**
     * Absent means "default". A malformed name is a 404: there is no such
     * connection to show or change.
     */
    private function connectionName(mixed $connection): string
    {
        if ($connection === null || $connection === '') {
            return EsbConnectionName::DEFAULT;
        }

        if (! is_string($connection) || ! EsbConnectionName::isValid($connection)) {
            throw new NotFoundHttpException('Unknown ESB connection.');
        }

        return $connection;
    }

    /**
     * The family set is code, not data, so an unknown one is a 404 rather than
     * a validation error -- there is no such resource to edit.
     */
    private function family(string $family): EsbFamily
    {
        return EsbFamily::tryFrom($family) ?? throw new NotFoundHttpException(
            sprintf('Unknown ESB base URL family "%s".', $family),
        );
    }
}
