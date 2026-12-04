<?php

namespace App\Actions\SimpleManufacturing;

use App\Actions\Support\DocumentWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Integrations\Contracts\SimpleManufacturingSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Delete a simple manufacturing entry in the ERP on behalf of a person
 * ([ESB-055]). The ERP refuses an authorized one whose stock was used.
 */
class DeleteSimpleManufacturing
{
    public function __construct(
        private readonly SimpleManufacturingSource $entries,
        private readonly DocumentWrites $writes,
    ) {}

    /**
     * @throws WriteAlreadyInFlight when another write on this entry is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function handle(string $number): void
    {
        $this->writes->delete(
            SimpleManufacturings::approvable(), $this->entries->provider(), $number,
            fn () => $this->entries->deleteEntry($number),
        );
    }
}
