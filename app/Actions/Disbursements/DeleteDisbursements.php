<?php

namespace App\Actions\Disbursements;

use App\Actions\Support\BulkDelete;
use App\Actions\Support\BulkDeleteResult;

/**
 * Delete several disbursements on behalf of a person ([ESB-038]).
 */
class DeleteDisbursements
{
    public function __construct(
        private readonly DeleteDisbursement $delete,
        private readonly BulkDelete $bulk,
    ) {}

    /**
     * @param  list<string>  $numbers
     */
    public function handle(array $numbers): BulkDeleteResult
    {
        return $this->bulk->handle($numbers, $this->delete->handle(...));
    }
}
