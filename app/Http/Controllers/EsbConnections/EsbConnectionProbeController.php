<?php

namespace App\Http\Controllers\EsbConnections;

use App\Authorization\Permission;
use App\Http\Controllers\Controller;
use App\Integrations\ESB\EsbConnectionName;
use App\Integrations\ESB\EsbFamily;
use App\Services\EsbConnectionInspector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class EsbConnectionProbeController extends Controller
{
    public function store(Request $request, string $family, EsbConnectionInspector $inspector): RedirectResponse
    {
        Gate::authorize(Permission::TestEsbConnections->value);

        $esbFamily = EsbFamily::tryFrom($family);

        abort_if($esbFamily === null, 404);

        // Named connections (ADR-035). Absent means "default".
        $connection = $request->input('connection');
        $connection = is_string($connection) && $connection !== '' ? $connection : EsbConnectionName::DEFAULT;

        abort_unless(EsbConnectionName::isValid($connection), 404);

        $result = $inspector->probe($esbFamily, $connection);

        return back()->with('probe', [
            'family' => $esbFamily->value,
            'connection' => $connection,
            ...$result,
        ]);
    }
}
