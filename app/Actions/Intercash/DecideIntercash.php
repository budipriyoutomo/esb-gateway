<?php

namespace App\Actions\Intercash;

use App\Actions\Support\DocumentWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Domain\Canonical\ApprovalDecision;
use App\Integrations\Contracts\IntercashSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Authorize or reject an intercash transfer in the ERP, on behalf of a
 * person ([ESB-067]). The vendor takes no reason. The write and audit rules
 * are DocumentWrites'.
 */
class DecideIntercash
{
    public function __construct(
        private readonly IntercashSource $transfers,
        private readonly DocumentWrites $writes,
    ) {}

    /**
     * @throws WriteAlreadyInFlight when another write on this transfer is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function handle(string $number, ApprovalDecision $decision): void
    {
        $this->writes->decide(
            IntercashTransfers::approvable(), $this->transfers->provider(), $number, $decision, null,
            fn () => $this->transfers->decideTransfer($number, $decision),
        );
    }
}
