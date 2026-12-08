<?php

namespace Tests\Fixtures;

/**
 * ESB Core customers ([ESB-074]): GET /customer and GET /customer/{customerID}.
 * Realistic stand-ins for the vendor's zero-valued examples; field names and
 * types are the vendor's.
 */
final class CoreCustomer
{
    use EsbEnvelope;

    public const ID = 41;

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function row(array $overrides = []): array
    {
        return [
            'customerID' => self::ID,
            'customerCode' => 'C-041',
            'customerName' => 'PT Sentosa Abadi',
            'customerCategoryID' => '2',
            'customerCategoryName' => 'Corporate',
            'address' => 'Jl. Sudirman 1',
            'picName' => 'Rina',
            'picPhone' => '0812000111',
            'paymentDueDays' => 30,
            'lockVat' => 0,
            'flagActive' => 1,
            ...$overrides,
        ];
    }

    /**
     * @param  list<array<string, mixed>>|null  $rows
     * @return array<string, mixed>
     */
    public static function listResponse(int $count = 1, int $page = 1, ?array $rows = null): array
    {
        return self::paginated('/customer', $rows ?? [self::row()], $count, $page);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function detail(array $overrides = []): array
    {
        return [
            'customerID' => self::ID,
            'customerCode' => 'C-041',
            'customerName' => 'PT Sentosa Abadi',
            'customerCategoryID' => 2,
            'paymentID' => 2,
            'paymentDueDays' => 30,
            'salesRepID' => 8,
            'receivableCoaNo' => '1103.001',
            'vatSubject' => 1,
            'lockVAT' => 0,
            'npwp' => '01.234.567.8-901.000',
            'customerTaxName' => 'PT Sentosa Abadi Tbk',
            'address' => 'Jl. Sudirman 1',
            'block' => 'A',
            'number' => '1',
            'rt' => '001',
            'rw' => '002',
            'subDistrict' => 'Karet',
            'district' => 'Setiabudi',
            'city' => 'Jakarta Selatan',
            'state' => 'DKI Jakarta',
            'country' => 'Indonesia',
            'zipCode' => '12920',
            'phone1' => '021555000',
            'phone2' => null,
            'fax' => null,
            'notes' => 'Kirim pagi',
            'flagActive' => 1,
            'companyID' => null,
            'companySupplierID' => null,
            'createdBy' => 'admin',
            'createdDate' => '2026-10-01 09:00:00',
            'editedBy' => null,
            'editedDate' => null,
            'customerTax' => [
                'customerTaxID' => 3,
                'customerID' => self::ID,
                'flagReferAddress' => 0,
                'addressTax' => 'Jl. Thamrin 9',
                'blockTax' => null,
                'numberTax' => '9',
                'rtTax' => null,
                'rwTax' => null,
                'subDistrictTax' => null,
                'districtTax' => 'Menteng',
                'cityTax' => 'Jakarta Pusat',
                'stateTax' => 'DKI Jakarta',
                'countryTax' => 'Indonesia',
                'zipCodeTax' => '10350',
                'phoneTax' => '021777000',
            ],
            'customerPic' => [
                ['picCustomerID' => 11, 'customerID' => self::ID, 'greetingID' => 2, 'picName' => 'Rina', 'cellPhone' => '0812000111', 'email' => 'rina@example.test', 'flagDefault' => 1, 'flagSendingSOEmail' => 1, 'flagActive' => 1],
            ],
            'customerBranch' => [
                ['customerBranchID' => 21, 'customerID' => self::ID, 'branchName' => 'Gudang Cikarang', 'flagActive' => 1],
            ],
            'customerBank' => [
                ['customerBankID' => 31, 'customerID' => self::ID, 'bankName' => 'BCA', 'bankAccountName' => 'PT Sentosa Abadi', 'bankAccountNumber' => '1234567890', 'flagActive' => 1],
            ],
            'image' => [],
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function detailResponse(array $overrides = []): array
    {
        return self::envelope('/customer/'.self::ID, self::detail($overrides));
    }
}
