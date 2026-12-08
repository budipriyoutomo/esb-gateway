<?php

namespace App\Integrations\ESB\Clients;

use App\Domain\Canonical\CustomerPricelist;
use App\Domain\Canonical\CustomerPricelistDraft;
use App\Domain\Canonical\CustomerPricelistPage;
use App\Domain\Canonical\CustomerPricelistQuery;
use App\Integrations\Contracts\CustomerPricelistSource;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Mappers\CustomerPricelistMapper;

/**
 * Adapter for ESB Core customer pricelists ([ESB-070]).
 *
 * Not used: /check (a create's duplicate check is the ERP's own), /export
 * (the gateway builds its CSV, ADR-031) and /pull, /push (copying between
 * parent and child companies).
 */
class CustomerPricelistClient implements CustomerPricelistSource
{
    public const PROVIDER = 'esb';

    private const FAMILY = EsbFamily::Core;

    private const PATH = '/customer-pricelist';

    public function __construct(
        private readonly EsbClient $client,
        private readonly CustomerPricelistMapper $mapper,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer-pricelist/get
     */
    public function listPrices(CustomerPricelistQuery $query): CustomerPricelistPage
    {
        $envelope = $this->client->get(
            self::FAMILY,
            self::PATH,
            array_filter([
                'page' => $query->page,
                'limit' => $query->limit,
                'customerName' => $query->customer,
                'productName' => $query->product,
            ], static fn (mixed $value): bool => $value !== null),
            operation: 'customer-pricelist.list',
        );

        return new CustomerPricelistPage(
            entries: $this->mapper->entriesFromRows($envelope->rows()),
            pagination: $envelope->pagination()?->toCanonical(),
        );
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer-pricelist-id/get
     */
    public function findPrice(int $id): ?CustomerPricelist
    {
        $envelope = $this->client->get(self::FAMILY, self::PATH.'/'.$id, operation: 'customer-pricelist.view');

        return $this->mapper->fromDetail($id, $envelope->resultArray());
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer-pricelist/post
     */
    public function createPrices(CustomerPricelistDraft $draft): void
    {
        $this->client->post(self::FAMILY, self::PATH, $this->mapper->createRequestFrom($draft), operation: 'customer-pricelist.create');
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer-pricelist-id/patch
     */
    public function updatePrice(int $id, CustomerPricelistDraft $draft): void
    {
        $this->client->patch(self::FAMILY, self::PATH.'/'.$id, $this->mapper->updateRequestFrom($draft), operation: 'customer-pricelist.update');
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer-pricelist-id/delete
     */
    public function deletePrice(int $id): void
    {
        $this->client->delete(self::FAMILY, self::PATH.'/'.$id, operation: 'customer-pricelist.delete');
    }
}
