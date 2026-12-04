<?php

namespace App\Actions\SimpleSales;

use App\Actions\Support\DocumentWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Integrations\Contracts\SimpleSaleSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Delete a simple sale and its items in the ERP on behalf of a person
 * ([ESB-059]). Which statuses may be deleted is the ERP's to judge.
 */
class DeleteSimpleSale
{
    public function __construct(
        private readonly SimpleSaleSource $sales,
        private readonly DocumentWrites $writes,
    ) {}

    /**
     * @throws WriteAlreadyInFlight when another write on this sale is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function handle(string $number): void
    {
        $this->writes->delete(
            SimpleSales::approvable(), $this->sales->provider(), $number,
            fn () => $this->sales->deleteSale($number),
        );
    }
}
