<?php

namespace App\Actions\SimpleManufacturing;

use App\Actions\Support\BulkDelete;
use App\Actions\Support\BulkDeleteResult;

/**
 * Delete several simple manufacturing entries on behalf of a person
 * ([ESB-055]).
 */
class DeleteSimpleManufacturings
{
    public function __construct(
        private readonly DeleteSimpleManufacturing $delete,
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
