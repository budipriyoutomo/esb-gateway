<?php

namespace App\Http\Requests\Customers;

use App\Domain\Canonical\CustomerQuery;
use App\Http\Requests\ListReferenceDataRequest;

/**
 * Validates the customer list filters before they reach the ESB ([ESB-074]).
 */
class ListCustomersRequest extends ListReferenceDataRequest
{
    public function toQuery(): CustomerQuery
    {
        return new CustomerQuery(
            page: $this->page(),
            limit: $this->limit(),
            search: $this->search(),
            activeOnly: $this->activeOnly(),
        );
    }
}
