<?php

namespace App\Http\Controllers\Customers;

use App\Actions\Customers\CustomerWrites;
use App\Actions\Support\RecordOperation;
use App\Http\Controllers\Concerns\HandlesRecordWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Delete and restore a customer ([ESB-074]). Authorization (esb.invoke +
 * customers.manage) is on the routes.
 */
class CustomerWriteController extends Controller
{
    use HandlesRecordWrites;

    public function destroy(int $customerId, Request $request, CustomerWrites $writes): RedirectResponse
    {
        return $this->recordWriteOutcome(
            label: 'Customer',
            name: $this->recordName($request, $customerId),
            routePrefix: 'customers',
            id: $customerId,
            operation: RecordOperation::Delete,
            write: fn () => $writes->delete($customerId),
        );
    }

    public function restore(int $customerId, Request $request, CustomerWrites $writes): RedirectResponse
    {
        return $this->recordWriteOutcome(
            label: 'Customer',
            name: $this->recordName($request, $customerId),
            routePrefix: 'customers',
            id: $customerId,
            operation: RecordOperation::Restore,
            write: fn () => $writes->restore($customerId),
        );
    }
}
