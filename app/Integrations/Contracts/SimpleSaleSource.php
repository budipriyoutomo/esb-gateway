<?php

namespace App\Integrations\Contracts;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\SimpleSale;
use App\Domain\Canonical\SimpleSaleDraft;
use App\Domain\Canonical\SimpleSalePage;
use App\Domain\Canonical\SimpleSaleQuery;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Reads simple sales ([ESB-058]), changes their state ([ESB-059]) and
 * creates and replaces them ([ESB-060]).
 */
interface SimpleSaleSource extends OutboundAdapter
{
    /**
     * @throws EsbException
     */
    public function listSales(SimpleSaleQuery $query): SimpleSalePage;

    /**
     * The sale with this number, or null when the provider answers
     * successfully with none.
     *
     * @throws EsbException a not-found refusal surfaces as EsbNotFoundException
     */
    public function findSale(string $number): ?SimpleSale;

    /**
     * @throws EsbException
     */
    public function decideSale(string $number, ApprovalDecision $decision): void;

    /**
     * @throws EsbException
     */
    public function deleteSale(string $number): void;

    /**
     * The new number, or null when the provider does not say it.
     *
     * @throws EsbException
     */
    public function createSale(SimpleSaleDraft $draft): ?string;

    /**
     * @throws EsbException
     */
    public function updateSale(string $number, SimpleSaleDraft $draft): void;
}
