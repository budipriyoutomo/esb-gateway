<?php

namespace App\Actions\CustomerPricelists;

use App\Actions\Support\MasterRecord;
use App\Actions\Support\RecordOperation;
use App\Actions\Support\RecordWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Audit\AuditAction;
use App\Domain\Canonical\CustomerPricelistDraft;
use App\Integrations\Contracts\CustomerPricelistSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Create customer prices, change one, or delete one ([ESB-070], S2/S3). The
 * rules are RecordWrites'.
 */
class CustomerPricelistWrites
{
    public function __construct(
        private readonly CustomerPricelistSource $prices,
        private readonly RecordWrites $writes,
    ) {}

    public static function record(): MasterRecord
    {
        return new MasterRecord(
            lockPrefix: 'customer-pricelist',
            audits: [
                RecordOperation::Create->value => AuditAction::CustomerPricelistCreated,
                RecordOperation::Update->value => AuditAction::CustomerPricelistUpdated,
                RecordOperation::Delete->value => AuditAction::CustomerPricelistDeleted,
            ],
            writeUnconfirmed: AuditAction::CustomerPricelistWriteUnconfirmed,
        );
    }

    /**
     * @param  string  $name  How the person knows it, e.g. "for PT Serlok Mulyosari".
     *
     * @throws WriteAlreadyInFlight when this person's previous create is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function create(CustomerPricelistDraft $draft, string $name): void
    {
        $this->writes->create(self::record(), $this->prices->provider(), fn () => $this->prices->createPrices($draft), [
            'name' => $name,
            'customer_id' => $draft->customerId,
            'lines' => count($draft->lines),
        ]);
    }

    /**
     * @throws WriteAlreadyInFlight when another write on this row is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function update(int $id, CustomerPricelistDraft $draft): void
    {
        $this->writes->run(self::record(), $this->prices->provider(), $id, RecordOperation::Update, fn () => $this->prices->updatePrice($id, $draft));
    }

    /**
     * @throws WriteAlreadyInFlight when another write on this row is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function delete(int $id): void
    {
        $this->writes->run(self::record(), $this->prices->provider(), $id, RecordOperation::Delete, fn () => $this->prices->deletePrice($id));
    }
}
