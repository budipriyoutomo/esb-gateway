<?php

namespace App\Integrations\Contracts;

use App\Domain\Canonical\Customer;
use App\Domain\Canonical\CustomerDraft;
use App\Domain\Canonical\CustomerPage;
use App\Domain\Canonical\CustomerQuery;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * A provider that keeps customers ([ESB-074]).
 */
interface CustomerSource extends OutboundAdapter
{
    /**
     * @throws EsbException
     */
    public function listCustomers(CustomerQuery $query): CustomerPage;

    /**
     * The customer with this id, or null when the provider answers
     * successfully with none.
     *
     * @throws EsbException a not-found refusal surfaces as EsbNotFoundException
     */
    public function findCustomer(int $id): ?Customer;

    /**
     * The unfinished documents that keep the ERP from deleting this
     * customer; empty when nothing does. Saves nothing.
     *
     * @return list<string>
     *
     * @throws EsbException
     */
    public function documentsBlockingDelete(int $id): array;

    /**
     * Create one. One attempt. Returns the new id, or null when the response
     * carries none.
     *
     * @throws EsbException
     */
    public function createCustomer(CustomerDraft $draft): ?int;

    /**
     * Replace one with the draft, contacts, branches and bank accounts
     * included. One attempt.
     *
     * @throws EsbException a not-found refusal surfaces as EsbNotFoundException
     */
    public function updateCustomer(int $id, CustomerDraft $draft): void;

    /**
     * Delete one. One attempt.
     *
     * @throws EsbException
     */
    public function deleteCustomer(int $id): void;

    /**
     * Restore a deleted one. One attempt.
     *
     * @throws EsbException
     */
    public function restoreCustomer(int $id): void;
}
