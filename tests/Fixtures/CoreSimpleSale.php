<?php

namespace Tests\Fixtures;

/**
 * ESB Core simple product sales responses ([ESB-058]–[ESB-061]). The
 * vendor's examples are zero-valued; the values here are realistic stand-ins,
 * only the field names and types are the vendor's.
 */
final class CoreSimpleSale
{
    use EsbEnvelope;

    public const NUMBER = 'SPS202611010001';

    public const PATH = '/sales/simple-product-sales';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function row(array $overrides = []): array
    {
        return [
            'additionalInfo' => 'Pesanan katering',
            'branchID' => 3,
            'branchName' => 'Outlet Kemang',
            'currencySign' => 'Rp',
            'customerAddress' => 'Jl. Kemang Raya 10',
            'customerBranchID' => 7,
            'customerID' => 41,
            'customerName' => 'PT Sentosa Abadi',
            'paymentID' => 2,
            'paymentName' => 'Credit',
            'simpleProductSalesDate' => '2026-11-01',
            'simpleProductSalesNum' => self::NUMBER,
            'simpleProductSalesTotal' => 1665000,
            'statusID' => 1,
            'statusName' => 'New',
            'vatInvoiceNum' => '010.000-26.00000001',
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
            'additionalInfo' => 'Pesanan katering',
            'authorizedBy' => '',
            'authorizedDate' => '',
            'authorizer' => ['fullName' => '', 'username' => ''],
            'branchID' => 3,
            'branchName' => 'Outlet Kemang',
            'coaName' => '',
            'coaNo' => '',
            'costTotal' => 150000,
            'createdBy' => 'budi',
            'createdDate' => '2026-11-01 08:15:00',
            'creator' => ['fullName' => 'Budi Santoso', 'username' => 'budi'],
            'currencyID' => 1,
            'currencySign' => 'Rp',
            'customerAddress' => 'Jl. Kemang Raya 10',
            'customerBranchID' => 7,
            'customerBranchName' => 'Cabang Kemang',
            'customerID' => 41,
            'customerMasterAddress' => 'Jl. Sudirman 1',
            'customerName' => 'PT Sentosa Abadi',
            'customerPicName' => 'Rina',
            'customerPicPhone' => '0812000111',
            'dueDate' => 30,
            'editedBy' => '',
            'editedDate' => '',
            'editor' => ['fullName' => '', 'username' => ''],
            'externalSalesNumber' => 'PO-CUST-77',
            'footNote' => 'Terima kasih',
            'image' => [['ID' => 0, 'imageUrl' => '', 'imageUrlText' => '', 'refNum' => '']],
            'locationID' => 11,
            'locationName' => 'Gudang Jadi',
            'paymentID' => 2,
            'paymentName' => 'Credit',
            'printData' => ['companyAddress' => '', 'companyLogo' => '', 'companyName' => ''],
            'productSalesTypeID' => 1,
            'productSalesTypeName' => 'Goods',
            'rate' => 1,
            'salesRepID' => 5,
            'salesRepName' => 'Andi',
            'simpleProductSalesCosts' => [
                [
                    'ID' => 801,
                    'amount' => 150000,
                    'coaNo' => '6101',
                    'description' => 'Biaya Kirim',
                    'notes' => 'Ongkir',
                    'simpleProductSalesNum' => self::NUMBER,
                ],
                // The vendor's placeholder row: no account, so not a cost.
                ['ID' => 0, 'amount' => 0, 'coaNo' => '', 'description' => '', 'notes' => '', 'simpleProductSalesNum' => ''],
            ],
            'simpleProductSalesDate' => '2026-11-01',
            'simpleProductSalesDetails' => [
                [
                    'ID' => 901,
                    'discount' => 10000,
                    'discountPercent' => 0,
                    'dppValue' => 1490000,
                    'flagLuxuryItem' => 0,
                    'hpp' => 9000,
                    'lastDetailPrice' => 0,
                    'lastPrice' => 0,
                    'lastPriceDate' => '',
                    'notes' => 'Kotak besar',
                    'price' => 15000,
                    'pricelistDate' => '',
                    'pricelistExpireDate' => '',
                    'pricelistPrice' => 0,
                    'pricelistSource' => 0,
                    'productCode' => 'FG001',
                    'productDetailID' => 2001,
                    'productID' => 77,
                    'productName' => 'Nasi Kotak',
                    'qty' => 100,
                    'simpleProductSalesNum' => self::NUMBER,
                    'stock' => 250,
                    'taxID' => 2,
                    'taxName' => 'PPN 11%',
                    'taxRate' => 11,
                    'total' => 1490000,
                    'uomID' => 4,
                    'uomName' => 'pcs',
                    'vat' => true,
                    'vatAmount' => 163900,
                    'vatName' => 'PPN',
                    'vatValue' => 11,
                ],
                [
                    'ID' => 902,
                    'discount' => 0,
                    'discountPercent' => 0,
                    'dppValue' => 25000,
                    'flagLuxuryItem' => 1,
                    'hpp' => null,
                    'notes' => '',
                    'price' => 25000,
                    'productCode' => 'FG002',
                    'productDetailID' => 2002,
                    'productID' => 78,
                    'productName' => 'Tumpeng Mini',
                    'qty' => 1,
                    'simpleProductSalesNum' => self::NUMBER,
                    'stock' => 0,
                    'taxID' => 0,
                    'taxName' => '',
                    'taxRate' => 0,
                    'total' => 25000,
                    'uomID' => 4,
                    'uomName' => 'pcs',
                    'vat' => false,
                    'vatAmount' => 0,
                    'vatName' => '',
                    'vatValue' => 0,
                ],
            ],
            'simpleProductSalesNum' => self::NUMBER,
            'simpleProductSalesTotal' => 1665000,
            'simpleProductSalesVat' => [
                'additionalInfoID' => 0,
                'facilityStampID' => 0,
                'statusCode' => '',
                'transactionTypeCode' => '',
            ],
            'statusID' => 1,
            'statusName' => 'New',
            'vatInvoiceNum' => '010.000-26.00000001',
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
     * A write's answer ([ESB-059]–[ESB-061]).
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
