<?php

namespace Tests\Fixtures;

/**
 * ESB Core customer pricelists ([ESB-070]): GET /customer-pricelist and
 * GET /customer-pricelist/{id}. Realistic stand-ins for the vendor's
 * zero-valued examples; field names and types are the vendor's. The detail
 * carries no ID of its own.
 */
final class CoreCustomerPricelist
{
    use EsbEnvelope;

    public const ID = 31;

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function row(array $overrides = []): array
    {
        return [
            'ID' => self::ID,
            'customerName' => 'PT Serlok Mulyosari',
            'productCode' => 'SL00048',
            'productName' => 'Nata de Coco',
            'uomName' => 'PCS',
            'currencyName' => 'IDR',
            'price' => 12500.5,
            'priceDate' => '2026-11-01',
            'expireDate' => '2026-12-31',
            ...$overrides,
        ];
    }

    /**
     * @param  list<array<string, mixed>>|null  $rows
     * @return array<string, mixed>
     */
    public static function listResponse(int $count = 1, int $page = 1, ?array $rows = null): array
    {
        return self::paginated('/customer-pricelist', $rows ?? [self::row()], $count, $page);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function detail(array $overrides = []): array
    {
        return [
            'customerID' => 7,
            'customerName' => 'PT Serlok Mulyosari',
            'productDetailID' => 1051,
            'productName' => 'Nata de Coco',
            'uomName' => 'PCS',
            'currencyID' => 1,
            'currencyName' => 'IDR',
            'price' => 12500.5,
            'priceDate' => '2026-11-01',
            'expireDate' => '2026-12-31',
            'createdBy' => 'admin',
            'createdDate' => '2026-10-30 09:15:00',
            'editedBy' => '',
            'editedDate' => '',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function detailResponse(array $overrides = []): array
    {
        return self::envelope('/customer-pricelist/'.self::ID, self::detail($overrides));
    }
}
