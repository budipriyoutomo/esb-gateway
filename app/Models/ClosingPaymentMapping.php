<?php

namespace App\Models;

use App\Support\Decimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A POS payment method of a closing recap -> the ERP account and merchant
 * discount rate Push Sales records it with (ADR-032, P30). sync-api sends
 * only the method's name; the account is the gateway's to decide.
 *
 * ADR-042: a row is either the method's default (`outlet_code` '') or its
 * account at one outlet, which comes first for that outlet's recaps.
 *
 * @property int $id
 * @property string $payment_method
 * @property string $outlet_code '' for the default.
 * @property string $coa_no
 * @property string|null $coa_name
 * @property string $merchant_discount_rate
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ClosingPaymentMapping extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'merchant_discount_rate' => 'decimal:4',
        ];
    }

    /**
     * A payment method as the gateway matches it: trimmed and upper-cased.
     */
    public static function keyOf(string $paymentMethod): string
    {
        return mb_strtoupper(trim($paymentMethod));
    }

    /**
     * An outlet code as stored: trimmed and upper-cased; null or blank is the
     * default ('').
     */
    public static function outletOf(?string $outletCode): string
    {
        return mb_strtoupper(trim((string) $outletCode));
    }

    /**
     * The mapping of a payment method at one outlet, or its default when no
     * outlet is given, however the POS spells its case. No fallback: see
     * ClosingMappingSet::payment() for the outlet-then-default lookup.
     */
    public static function findFor(string $paymentMethod, ?string $outletCode = null): ?self
    {
        return self::query()
            ->whereRaw('UPPER(payment_method) = ?', [self::keyOf($paymentMethod)])
            ->where('outlet_code', self::outletOf($outletCode))
            ->first();
    }

    /**
     * How the audit log names a mapping: "CASH", or "CASH@STTSM" for an
     * outlet's own account.
     */
    public static function auditKey(string $paymentMethod, ?string $outletCode): string
    {
        $outlet = self::outletOf($outletCode);

        return self::keyOf($paymentMethod).($outlet === '' ? '' : '@'.$outlet);
    }

    public function isDefault(): bool
    {
        // Null until read back when created without one: the column's default.
        return self::outletOf($this->outlet_code) === '';
    }

    /**
     * @return array{paymentMethod: string, outletCode: string|null, coaNo: string, coaName: string|null, merchantDiscountRate: string}
     */
    public function toView(): array
    {
        return [
            'paymentMethod' => $this->payment_method,
            'outletCode' => $this->isDefault() ? null : self::outletOf($this->outlet_code),
            'coaNo' => $this->coa_no,
            'coaName' => $this->coa_name,
            'merchantDiscountRate' => Decimal::trim($this->merchant_discount_rate),
        ];
    }
}
