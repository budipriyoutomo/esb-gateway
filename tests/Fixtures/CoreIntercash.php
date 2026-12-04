<?php

namespace Tests\Fixtures;

/**
 * ESB Core intercash responses ([ESB-066]–[ESB-069]). The vendor's examples
 * are zero-valued; the values here are realistic stand-ins, only the field
 * names and types are the vendor's.
 */
final class CoreIntercash
{
    use EsbEnvelope;

    public const NUMBER = 'IC202611010001';

    public const PATH = '/intercash';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function row(array $overrides = []): array
    {
        return [
            'additionalInfo' => 'Setor kas kecil',
            'destinationBranchID' => 5,
            'destinationBranchName' => 'Outlet Senopati',
            'destinationCoaNo' => '1102',
            'intercashDate' => '2026-11-01',
            'intercashNum' => self::NUMBER,
            'sourceBranchID' => 3,
            'sourceBranchName' => 'Outlet Kemang',
            'sourceCoaNo' => '1101',
            'sourceTotal' => 2500000,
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
            ...self::row(),
            'amount' => 2500000,
            'authorizedBy' => '',
            'authorizedDate' => '',
            'authorizerName' => '',
            'createdBy' => 'budi',
            'createdDate' => '2026-11-01 08:15:00',
            'creatorName' => 'Budi Santoso',
            'destinationCoaDescription' => 'Bank BCA Senopati',
            'destinationCurrencyID' => 1,
            'destinationCurrencySign' => 'Rp',
            'destinationRate' => 1,
            'destinationTotal' => 2490000,
            'editedBy' => '',
            'editedDate' => '',
            'editorName' => '',
            'imageUrls' => ['https://files.esb.co.id/intercash/ic-1.jpg'],
            'otherExpenses' => 10000,
            'otherExpensesCoaDescription' => 'Biaya Administrasi Bank',
            'otherExpensesCoaNo' => '6201',
            'sourceCoaDescription' => 'Kas Kemang',
            'sourceCurrencyID' => 1,
            'sourceCurrencySign' => 'Rp',
            'sourceRate' => 1,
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
