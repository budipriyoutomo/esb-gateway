<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What the ESB calls a POS payment method (ADR-046). Push Sales sends this
 * name; the ESB refuses one it does not know. Several POS methods may share
 * one ESB name.
 *
 * @property int $id
 * @property string $method_key ClosingPaymentMapping::keyOf() of the POS name.
 * @property string $payment_method
 * @property string $esb_name
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ClosingPaymentName extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array{paymentMethod: string, esbName: string}
     */
    public function toView(): array
    {
        return ['paymentMethod' => $this->payment_method, 'esbName' => $this->esb_name];
    }
}
