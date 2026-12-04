<?php

namespace App\Actions\Intercash;

use App\Actions\Support\DocumentWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Integrations\Contracts\IntercashSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Delete an intercash transfer in the ERP on behalf of a person
 * ([ESB-067]). Which statuses may be deleted is the ERP's to judge.
 */
class DeleteIntercash
{
    public function __construct(
        private readonly IntercashSource $transfers,
        private readonly DocumentWrites $writes,
    ) {}

    /**
     * @throws WriteAlreadyInFlight when another write on this transfer is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function handle(string $number): void
    {
        $this->writes->delete(
            IntercashTransfers::approvable(), $this->transfers->provider(), $number,
            fn () => $this->transfers->deleteTransfer($number),
        );
    }
}
