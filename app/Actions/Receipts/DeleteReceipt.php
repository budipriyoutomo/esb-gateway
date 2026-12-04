<?php

namespace App\Actions\Receipts;

use App\Actions\Support\DocumentWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Integrations\Contracts\ReceiptSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Delete a receipt in the ERP on behalf of a person ([ESB-063]). Which
 * statuses may be deleted is the ERP's to judge.
 */
class DeleteReceipt
{
    public function __construct(
        private readonly ReceiptSource $receipts,
        private readonly DocumentWrites $writes,
    ) {}

    /**
     * @throws WriteAlreadyInFlight when another write on this receipt is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function handle(string $number): void
    {
        $this->writes->delete(
            Receipts::approvable(), $this->receipts->provider(), $number,
            fn () => $this->receipts->deleteReceipt($number),
        );
    }
}
