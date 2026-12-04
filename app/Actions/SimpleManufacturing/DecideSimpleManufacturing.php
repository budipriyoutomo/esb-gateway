<?php

namespace App\Actions\SimpleManufacturing;

use App\Actions\Support\DocumentWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Domain\Canonical\ApprovalDecision;
use App\Integrations\Contracts\SimpleManufacturingSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Authorize or reject a simple manufacturing entry in the ERP, on behalf of
 * a person ([ESB-055]). The vendor takes no reason. The write and audit rules
 * are DocumentWrites'.
 */
class DecideSimpleManufacturing
{
    public function __construct(
        private readonly SimpleManufacturingSource $entries,
        private readonly DocumentWrites $writes,
    ) {}

    /**
     * @throws WriteAlreadyInFlight when another write on this entry is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function handle(string $number, ApprovalDecision $decision): void
    {
        $this->writes->decide(
            SimpleManufacturings::approvable(), $this->entries->provider(), $number, $decision, null,
            fn () => $this->entries->decideEntry($number, $decision),
        );
    }
}
