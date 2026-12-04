<?php

namespace Tests\Fixtures;

/**
 * ESB Core simple manufacturing responses ([ESB-054]–[ESB-057]). The
 * vendor's examples are zero-valued; the values here are realistic stand-ins,
 * only the field names and types are the vendor's.
 */
final class CoreSimpleManufacturing
{
    use EsbEnvelope;

    public const NUMBER = 'SM202611010001';

    public const PATH = '/production/simple-manufacturing';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function row(array $overrides = []): array
    {
        return [
            'bomCode' => 'WIP001',
            'bomID' => 2429,
            'bomName' => 'TEPUNG SWEET MIX',
            'bomTypeID' => 1,
            'bomTypeName' => 'Assembly',
            'branchID' => 3,
            'branchName' => 'Outlet Kemang',
            'manufacturingQty' => 2.5,
            'simpleManufacturingDate' => '2026-11-01',
            'simpleManufacturingNum' => self::NUMBER,
            'statusID' => 1,
            'statusName' => 'New',
            ...$overrides,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public static function list(array $rows, int $count = 1, int $page = 1): array
    {
        return self::paginated(self::PATH, $rows, $count, $page);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function detailResult(array $overrides = []): array
    {
        return [
            'additionalInfo' => 'Produksi pagi',
            'authorizedBy' => '',
            'authorizedDate' => '',
            'authorizerFullName' => '',
            'bomCode' => 'WIP001',
            'bomID' => 2429,
            'bomName' => 'TEPUNG SWEET MIX',
            'bomTypeID' => 1,
            'bomTypeName' => 'Assembly',
            'branchID' => 3,
            'branchName' => 'Outlet Kemang',
            'createdBy' => 'budi',
            'createdDate' => '2026-11-01 08:15:00',
            'creatorFullName' => 'Budi Santoso',
            'destinationLocationID' => 12,
            'destinationLocationName' => 'Gudang Jadi',
            'editedBy' => '',
            'editedDate' => '',
            'editorFullName' => '',
            'manufacturingQty' => 2.5,
            'originLocationID' => 11,
            'originLocationName' => 'Gudang Bahan',
            'productCode' => 'SL00048',
            'productName' => 'Tepung Sweet Mix',
            'simpleManufacturingDate' => '2026-11-01',
            'simpleManufacturingMaterials' => [
                [
                    'ID' => 501,
                    'formulaQty' => 1.2,
                    'hpp' => 15000,
                    'printGroup' => '',
                    'productCode' => 'BB001',
                    'productDetailID' => 1051,
                    'productID' => 77,
                    'productName' => 'Tepung Terigu',
                    'qty' => 3,
                    'simpleManufacturingNum' => self::NUMBER,
                    'stockQty' => 40,
                    'subtitutionManufacturing' => [['productDetailID' => null, 'productName' => null]],
                    'systemQty' => 40,
                    'uomID' => 4,
                    'uomName' => 'kg',
                ],
                [
                    'ID' => 502,
                    'formulaQty' => 0.4,
                    'hpp' => 0,
                    'printGroup' => '',
                    'productCode' => 'BB002',
                    'productDetailID' => 1052,
                    'productID' => 78,
                    'productName' => 'Gula Pasir',
                    'qty' => 1,
                    'simpleManufacturingNum' => self::NUMBER,
                    'stockQty' => 0,
                    'subtitutionManufacturing' => [],
                    'systemQty' => null,
                    'uomID' => 4,
                    'uomName' => 'kg',
                ],
            ],
            'simpleManufacturingNum' => self::NUMBER,
            'simpleManufacturingResults' => [
                [
                    'ID' => 601,
                    'actualTotalQty' => 2.5,
                    'convertionQty' => 1,
                    'expiredDate' => '2026-12-01',
                    'formulaQty' => 1,
                    'hpp' => 21000,
                    'manufacturingQty' => 2.5,
                    'productCode' => 'SL00048',
                    'productDetailID' => 2001,
                    'productName' => 'Tepung Sweet Mix',
                    'qty' => 2.5,
                    'simpleManufacturingNum' => self::NUMBER,
                    'uomID' => 4,
                    'uomName' => 'kg',
                    'weightFactor' => null,
                ],
            ],
            'statusID' => 1,
            'statusName' => 'New',
            'uomName' => 'kg',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function detail(array $overrides = []): array
    {
        return self::envelope(self::PATH.'/'.self::NUMBER, self::detailResult($overrides));
    }

    /**
     * @return array<string, mixed>
     */
    public static function stockCheck(bool $used): array
    {
        return self::envelope(self::PATH.'/stock-check/'.self::NUMBER, ['isStockHasBeenUsed' => $used]);
    }

    /**
     * A write's answer ([ESB-055]–[ESB-057]).
     *
     * @return array<string, mixed>
     */
    public static function write(string $code = 'EC03100000', string $message = 'OK', string $status = 'ok', mixed $result = null): array
    {
        return [
            ...self::envelope(self::PATH, $result),
            'status' => $status,
            'code' => $code,
            'message' => $message,
        ];
    }

    /**
     * EC03100003 with the vendor's per-field errors.
     *
     * @param  list<array{field: string, message: string}>  $errors
     * @return array<string, mixed>
     */
    public static function validationFailure(array $errors): array
    {
        return [
            ...self::write('EC03100003', 'Validation Error', 'fail'),
            'errors' => array_map(static fn (array $error): array => [
                'attribute' => $error['field'],
                'field' => $error['field'],
                'code' => 'EC03100003',
                'message' => $error['message'],
            ], $errors),
        ];
    }
}
