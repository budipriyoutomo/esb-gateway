<?php

namespace App\Integrations\ESB\Clients;

use App\Domain\Canonical\Customer;
use App\Domain\Canonical\CustomerDraft;
use App\Domain\Canonical\CustomerPage;
use App\Domain\Canonical\CustomerQuery;
use App\Integrations\Contracts\CustomerSource;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Mappers\CustomerMapper;

/**
 * Adapter for ESB Core customers ([ESB-074]).
 *
 * Not used: /customer/list (the paginated /customer is), /export (the
 * gateway builds its own CSV), /upload, /cross-customer, /asset-images and
 * /pull, /push (copying between parent and child companies; the gateway's
 * master sync copies between connections instead, ADR-036).
 */
class CustomerClient implements CustomerSource
{
    public const PROVIDER = 'esb';

    private const FAMILY = EsbFamily::Core;

    private const PATH = '/customer';

    public function __construct(
        private readonly EsbClient $client,
        private readonly CustomerMapper $mapper,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer/get
     */
    public function listCustomers(CustomerQuery $query): CustomerPage
    {
        $envelope = $this->client->get(
            self::FAMILY,
            self::PATH,
            array_filter([
                'page' => $query->page,
                'limit' => $query->limit,
                'customerName' => $query->search,
                'customerCode' => $query->code,
                'flagActive' => $query->activeOnly === null ? null : (int) $query->activeOnly,
            ], static fn (mixed $value): bool => $value !== null),
            operation: 'customer.list',
        );

        return new CustomerPage(
            customers: $this->mapper->summariesFromRows($envelope->rows()),
            pagination: $envelope->pagination()?->toCanonical(),
        );
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer-customerID/get
     */
    public function findCustomer(int $id): ?Customer
    {
        $envelope = $this->client->get(self::FAMILY, self::PATH.'/'.$id, operation: 'customer.view');

        return $this->mapper->fromDetail($envelope->resultArray());
    }

    /**
     * A POST the vendor documents as saving nothing, so it is sent as a
     * read (postRead, ADR-025). The vendor answers a map of transaction
     * type => reference numbers, empty or null when nothing blocks.
     *
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer-customerID--validation-before-delete/post
     */
    public function documentsBlockingDelete(int $id): array
    {
        $envelope = $this->client->postRead(self::FAMILY, self::PATH.'/'.$id.'/validation-before-delete', [], operation: 'customer.check-delete');

        return $this->mapper->blockingDocumentsFrom($envelope->result);
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer/post
     */
    public function createCustomer(CustomerDraft $draft): ?int
    {
        $envelope = $this->client->post(self::FAMILY, self::PATH, $this->mapper->requestFrom($draft), operation: 'customer.create');

        return $this->mapper->createdIdFrom($envelope->result);
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer-customerID/put
     */
    public function updateCustomer(int $id, CustomerDraft $draft): void
    {
        $this->client->put(self::FAMILY, self::PATH.'/'.$id, $this->mapper->requestFrom($draft), operation: 'customer.update');
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer-customerID/delete
     */
    public function deleteCustomer(int $id): void
    {
        $this->client->delete(self::FAMILY, self::PATH.'/'.$id, operation: 'customer.delete');
    }

    /**
     * @throws EsbException
     *
     * @see https://developers.esb.co.id/esb-core/#/paths/customer-customerID--restore/patch
     */
    public function restoreCustomer(int $id): void
    {
        $this->client->patch(self::FAMILY, self::PATH.'/'.$id.'/restore', operation: 'customer.restore');
    }
}
