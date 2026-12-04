<?php

namespace App\Actions\SimpleSales;

use App\Actions\Support\DocumentWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Domain\Canonical\ApprovalDecision;
use App\Integrations\Contracts\SimpleSaleSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Authorize or reject a simple sale in the ERP, on behalf of a person
 * ([ESB-059]). The vendor takes no reason. The write and audit rules are
 * DocumentWrites'.
 */
class DecideSimpleSale
{
    public function __construct(
        private readonly SimpleSaleSource $sales,
        private readonly DocumentWrites $writes,
    ) {}

    /**
     * @throws WriteAlreadyInFlight when another write on this sale is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function handle(string $number, ApprovalDecision $decision): void
    {
        $this->writes->decide(
            SimpleSales::approvable(), $this->sales->provider(), $number, $decision, null,
            fn () => $this->sales->decideSale($number, $decision),
        );
    }
}
