<?php

namespace App\Http\Requests\PosMasters;

use App\Http\Requests\ClosingRecaps\SaveClosingPaymentMappingRequest;

/**
 * A POS payment method's ERP account together with the ESB's name for it:
 * all Push Sales needs to send it (ADR-046).
 */
class StorePosPaymentRequest extends SaveClosingPaymentMappingRequest
{
    public const NAME_MAX = 100;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'esbName' => ['required', 'string', 'max:'.self::NAME_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['esbName.required' => 'Enter the name the ESB has for this payment method.'];
    }

    public function esbName(): string
    {
        return trim($this->string('esbName')->value());
    }
}
