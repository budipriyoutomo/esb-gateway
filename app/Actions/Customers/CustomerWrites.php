<?php

namespace App\Actions\Customers;

use App\Actions\Support\MasterRecord;
use App\Actions\Support\RecordInUse;
use App\Actions\Support\RecordOperation;
use App\Actions\Support\RecordWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Audit\AuditAction;
use App\Domain\Canonical\CustomerDraft;
use App\Integrations\Contracts\CustomerSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Writes on customers ([ESB-074]). The rules are RecordWrites'.
 */
class CustomerWrites
{
    public function __construct(
        private readonly CustomerSource $customers,
        private readonly RecordWrites $writes,
    ) {}

    public static function record(): MasterRecord
    {
        return new MasterRecord(
            lockPrefix: 'customer',
            audits: [
                RecordOperation::Delete->value => AuditAction::CustomerDeleted,
                RecordOperation::Restore->value => AuditAction::CustomerRestored,
                RecordOperation::Create->value => AuditAction::CustomerCreated,
                RecordOperation::Update->value => AuditAction::CustomerUpdated,
            ],
            writeUnconfirmed: AuditAction::CustomerWriteUnconfirmed,
        );
    }

    /**
     * @throws WriteAlreadyInFlight when another write on this record is still running
     * @throws RecordInUse when unfinished sales documents still name the customer
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function delete(int $id): void
    {
        // The pre-check saves nothing: it runs before the guarded write, so
        // its own failure is never mistaken for an unconfirmed delete.
        if ($this->customers->documentsBlockingDelete($id) !== []) {
            throw new RecordInUse;
        }

        $this->writes->run(self::record(), $this->customers->provider(), $id, RecordOperation::Delete, fn () => $this->customers->deleteCustomer($id));
    }

    /**
     * @throws WriteAlreadyInFlight when another write on this record is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function restore(int $id): void
    {
        $this->writes->run(self::record(), $this->customers->provider(), $id, RecordOperation::Restore, fn () => $this->customers->restoreCustomer($id));
    }

    /**
     * @throws WriteAlreadyInFlight when this person's previous create is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function create(CustomerDraft $draft): ?int
    {
        $id = $this->writes->create(self::record(), $this->customers->provider(), fn () => $this->customers->createCustomer($draft), ['name' => $draft->name]);

        return is_int($id) ? $id : null;
    }

    /**
     * @throws WriteAlreadyInFlight when another write on this record is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function update(int $id, CustomerDraft $draft): void
    {
        $this->writes->run(self::record(), $this->customers->provider(), $id, RecordOperation::Update, fn () => $this->customers->updateCustomer($id, $draft));
    }
}
