<?php

namespace App\Integrations\Contracts;

use App\Domain\Canonical\CustomerPricelist;
use App\Domain\Canonical\CustomerPricelistDraft;
use App\Domain\Canonical\CustomerPricelistPage;
use App\Domain\Canonical\CustomerPricelistQuery;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * A provider that keeps prices per customer ([ESB-070]).
 */
interface CustomerPricelistSource extends OutboundAdapter
{
    /**
     * @throws EsbException
     */
    public function listPrices(CustomerPricelistQuery $query): CustomerPricelistPage;

    /**
     * The price with this id, or null when the provider answers
     * successfully with none.
     *
     * @throws EsbException a not-found refusal surfaces as EsbNotFoundException
     */
    public function findPrice(int $id): ?CustomerPricelist;

    /**
     * Create one row per line. The provider returns nothing. One attempt.
     *
     * @throws EsbException
     */
    public function createPrices(CustomerPricelistDraft $draft): void;

    /**
     * Replace one row with the draft's one line. One attempt.
     *
     * @throws EsbException a not-found refusal surfaces as EsbNotFoundException
     */
    public function updatePrice(int $id, CustomerPricelistDraft $draft): void;

    /**
     * Delete one row. One attempt.
     *
     * @throws EsbException
     */
    public function deletePrice(int $id): void;
}
