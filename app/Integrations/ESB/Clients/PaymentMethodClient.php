<?php

namespace App\Integrations\ESB\Clients;

use App\Integrations\Contracts\PaymentMethodSource;
use App\Integrations\ESB\EsbConnectionResolver;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Mappers\PaymentMethodMapper;

/**
 * Adapter for ESB OMS Master POS get-payment-method, read-only ([ESB-028]).
 *
 * The POS host takes HTTP Basic with a backend username and password
 * (ADR-039) and answers groups without an envelope (ADR-047).
 */
class PaymentMethodClient implements PaymentMethodSource
{
    public const PROVIDER = 'esb';

    private const FAMILY = EsbFamily::Pos;

    public function __construct(
        private readonly EsbClient $client,
        private readonly EsbConnectionResolver $connections,
        private readonly PaymentMethodMapper $mapper,
    ) {}

    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * @see https://developers.esb.co.id/esb-oms/#api-Master_POS-get-payment-method
     */
    public function listPaymentMethods(string $branchCode): array
    {
        // An inherited credential is the Core session, which this host does
        // not take: its refusal would only log the Core session out.
        if ($this->connections->auth(self::FAMILY)['family'] !== self::FAMILY->value) {
            throw new EsbConfigurationException('The pos ESB family has no credential of its own. Set its backend username and password (Basic auth).');
        }

        return $this->mapper->fromGroups($this->client->postReadGroups(
            self::FAMILY,
            '/external/general/get-payment-method',
            ['filterBranchCode' => $branchCode],
            groupKey: 'paymentMethods',
            operation: 'payment-methods.list',
        ));
    }
}
