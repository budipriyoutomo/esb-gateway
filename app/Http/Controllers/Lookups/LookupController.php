<?php

namespace App\Http\Controllers\Lookups;

use App\Actions\Menus\ListOmsMenus;
use App\Domain\Canonical\LookupKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lookups\LookupRequest;
use App\Integrations\Contracts\LookupSource;
use App\Integrations\ESB\Exceptions\EsbException;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * JSON for searchable pickers ([ESB-019]). An ESB failure is rendered as
 * JSON by EsbExceptionRenderer.
 */
class LookupController extends Controller
{
    public function show(LookupKind $kind, LookupRequest $request, LookupSource $lookups, ListOmsMenus $omsMenus): JsonResponse
    {
        $query = $request->toQuery();
        $search = trim((string) $query->search);

        // ADR-044: the ESB cannot search its OMS menus by name, so the whole
        // list is searched, as on /menus?source=oms.
        if ($kind === LookupKind::PosMenus && $search !== '') {
            try {
                return response()->json($omsMenus->searchOptions($search, $query->page, $query->limit));
            } catch (EsbException $e) {
                throw $e;
            } catch (RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        return response()->json($lookups->lookup($kind, $query));
    }
}
