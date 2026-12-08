<?php

namespace App\Http\Controllers\CustomerPricelists;

use App\Actions\CustomerPricelists\CustomerPricelistWrites;
use App\Actions\Support\RecordOperation;
use App\Http\Controllers\Concerns\HandlesRecordWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Deleting a customer price ([ESB-070], S2). Authorization (esb.invoke +
 * customer-pricelists.manage) is on the route.
 */
class CustomerPricelistWriteController extends Controller
{
    use HandlesRecordWrites;

    public function destroy(int $customerPricelistId, Request $request, CustomerPricelistWrites $writes): RedirectResponse
    {
        return $this->recordWriteOutcome(
            label: 'Customer price',
            name: $this->recordName($request, $customerPricelistId),
            routePrefix: 'customer-pricelists',
            id: $customerPricelistId,
            operation: RecordOperation::Delete,
            write: fn () => $writes->delete($customerPricelistId),
        );
    }
}
