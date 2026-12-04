<?php

namespace Tests\Fixtures;

/**
 * ESB Core receipt responses ([ESB-062]–[ESB-065]). The vendor's examples
 * are zero-valued; the values here are realistic stand-ins, only the field
 * names and types are the vendor's. The detail carries no receiptNum,
 * statusName or branchName -- as documented.
 */
final class CoreReceipt
{
    use EsbEnvelope;

    public const NUMBER = 'RC202611010001';

    public const PATH = '/receipt';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function row(array $overrides = []): array
    {
        return [
            'additionalInfo' => 'Jual minyak goreng bekas',
            'branchName' => 'Outlet Kemang',
            'customerName' => 'PT Sentosa Abadi',
            'grandTotal' => 1390000,
            'hasApproval' => true,
            'paymentType' => 'Credit',
            'receiptDate' => '2026-11-01',
            'receiptNum' => self::NUMBER,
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
            'additionalInfo' => 'Jual minyak goreng bekas',
            'authorizedBy' => '',
            'authorizedDate' => '',
            'branchID' => 3,
            'createdBy' => 'budi',
            'createdDate' => '2026-11-01 08:15:00',
            'creditTerm' => 30,
            'currencyID' => 1,
            'currencyName' => 'Rupiah',
            'currencySign' => 'Rp',
            'customerID' => 41,
            'customerName' => 'PT Sentosa Abadi',
            'editedBy' => '',
            'editedDate' => '',
            'grandTotal' => 1390000,
            'imageAttachments' => ['https://files.esb.co.id/receipt/rc-1.pdf', ''],
            'paymentID' => 2,
            'rate' => 1,
            'receiptCoa' => '',
            'receiptCoaDescription' => '',
            'receiptDate' => '2026-11-01',
            'receiptDetail' => [
                [
                    'amount' => 1000000,
                    'branchID' => 3,
                    'coaDescription' => 'Pendapatan Lain-lain',
                    'coaNo' => '7101',
                    'description' => 'Minyak bekas 100 liter',
                ],
                [
                    'amount' => 390000,
                    'branchID' => 5,
                    'coaDescription' => 'Pendapatan Sewa',
                    'coaNo' => '7102',
                    'description' => 'Sewa rak',
                ],
                // The vendor's placeholder row: no account, so not a line.
                ['amount' => 0, 'branchID' => 0, 'coaDescription' => '', 'coaNo' => '', 'description' => ''],
            ],
            'receiptDueDate' => '2026-12-01',
            'reference' => 'INV-CUST-77',
            'statusID' => 1,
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
     * GET /branch for the branch names the detail lacks.
     *
     * @return array<string, mixed>
     */
    public static function branches(): array
    {
        return self::envelope('/branch', [
            ['branchID' => 3, 'branchName' => 'Outlet Kemang', 'branchCode' => 'KMG', 'flagActive' => 1],
            ['branchID' => 5, 'branchName' => 'Outlet Senopati', 'branchCode' => 'SNP', 'flagActive' => 1],
        ]);
    }

    /**
     * A write's answer (S2-S4).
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
}
