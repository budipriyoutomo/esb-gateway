<?php

namespace App\Integrations\ESB\Mappers;

use App\Domain\Canonical\PaymentMethod;
use App\Integrations\ESB\Clients\PaymentMethodClient;

/**
 * Maps ESB OMS get-payment-method onto the canonical PaymentMethod
 * ([ESB-028]). ESB responses are untrusted input (docs/10-security.md): a
 * row without a name is dropped, as the name is what the ESB matches.
 */
class PaymentMethodMapper
{
    /**
     * @param  list<array<string, mixed>>  $groups
     * @return list<PaymentMethod>
     */
    public function fromGroups(array $groups): array
    {
        $methods = [];

        foreach ($groups as $group) {
            $type = $this->text($group['paymentMethodType'] ?? null);
            $rows = $group['paymentMethods'] ?? null;

            foreach (is_array($rows) ? $rows : [] as $row) {
                $name = is_array($row) ? $this->text($row['paymentMethodName'] ?? null) : null;

                if (! is_array($row) || $name === null) {
                    continue;
                }

                $id = $row['paymentMethodID'] ?? null;

                $methods[] = new PaymentMethod(
                    provider: PaymentMethodClient::PROVIDER,
                    id: is_numeric($id) && (int) $id > 0 ? (int) $id : null,
                    code: $this->text($row['paymentMethodCode'] ?? null),
                    name: $name,
                    type: $type,
                );
            }
        }

        return $methods;
    }

    private function text(mixed $value): ?string
    {
        return (is_string($value) || is_int($value)) && trim((string) $value) !== '' ? (string) $value : null;
    }
}
