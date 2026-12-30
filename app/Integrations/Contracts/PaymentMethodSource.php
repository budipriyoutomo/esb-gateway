<?php

namespace App\Integrations\Contracts;

use App\Domain\Canonical\PaymentMethod;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * A provider that can be asked for the payment methods of one branch.
 * Read-only: the ESB documents no write for them ([ESB-028]).
 */
interface PaymentMethodSource extends OutboundAdapter
{
    /**
     * Every payment method of the branch; the provider does not page them.
     *
     * @return list<PaymentMethod>
     *
     * @throws EsbException
     * @throws EsbConfigurationException when the connection is not set up
     */
    public function listPaymentMethods(string $branchCode): array;
}
