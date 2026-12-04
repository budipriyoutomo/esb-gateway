<?php

namespace App\Actions\Receipts;

use App\Actions\Support\DocumentWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Domain\Canonical\ApprovalDecision;
use App\Integrations\Contracts\ReceiptSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Authorize or reject a receipt in the ERP, on behalf of a person
 * ([ESB-063]). A rejection may carry a reason. The write and audit rules are
 * DocumentWrites'.
 */
class DecideReceipt
{
    public function __construct(
        private readonly ReceiptSource $receipts,
        private readonly DocumentWrites $writes,
    ) {}

    /**
     * @throws WriteAlreadyInFlight when another write on this receipt is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function handle(string $number, ApprovalDecision $decision, ?string $reason = null): void
    {
        $this->writes->decide(
            Receipts::approvable(), $this->receipts->provider(), $number, $decision, $reason,
            fn (?string $reason) => $this->receipts->decideReceipt($number, $decision, $reason),
        );
    }
}
