<?php

namespace Tests\Fixtures;

/**
 * ESB Core Purchase Invoice responses: GET /purchase/purchase-invoices and
 * GET /purchase/purchase-invoices/{purchaseInvoiceNum}, in the shape of the
 * vendor's OpenAPI schema. The vendor's examples are zero-valued, so the
 * values here are realistic stand-ins; only the field names and types are the
 * vendor's.
 */
final class CorePurchaseInvoice
{
    public const NUMBER = 'PI202603260005';

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function row(array $overrides = []): array
    {
        return [
            'additionalInfo' => 'March supplies',
            'branchID' => 3,
            'branchName' => 'Outlet Senopati',
            'createdBy' => 'andi',
            'createdByFullName' => 'Andi Wijaya',
            'currencyID' => 1,
            'currencySign' => 'Rp',
            'invoiceTotal' => 1160000,
            'purchaseInvoiceDate' => '2026-03-26',
            'purchaseInvoiceDueDate' => '2026-04-25',
            'purchaseInvoiceNum' => self::NUMBER,
            'statusID' => 1,
            'statusName' => 'New',
            'supplierID' => 14,
            'supplierInvoiceNum' => 'INV/SUP/0331',
            'supplierName' => 'PT Sumber Air',
            ...$overrides,
        ];
    }

    /**
     * An invoice of 200 bottles received on GR202603250002 (ordered on
     * PO202603200001), with freight on account 6100.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function detail(array $overrides = []): array
    {
        return [
            'additionalInfo' => 'March supplies',
            'authorizedBy' => '',
            'authorizedDate' => '',
            'authorizer' => ['fullName' => '', 'username' => ''],
            'branchID' => 3,
            'branchName' => 'Outlet Senopati',
            'costTotal' => 50000,
            'costs' => [
                ['ID' => 1, 'amount' => 50000, 'coaDescription' => 'Freight', 'coaNo' => '6100'],
            ],
            'createdBy' => 'andi',
            'createdDate' => '2026-03-26 09:15:00',
            'creator' => ['fullName' => 'Andi Wijaya', 'username' => 'andi'],
            'currencyID' => 1,
            'currencyName' => 'Rupiah',
            'currencySign' => 'Rp',
            'details' => [
                [
                    'ID' => 1,
                    'branchName' => 'Outlet Senopati',
                    'costCenterID' => 0,
                    'costCenterName' => '',
                    'discount' => 1000,
                    'discountPercent' => 2.5,
                    'dppValue' => 999000,
                    'flagLuxuryItem' => 0,
                    'lastPrice' => 5000,
                    'poDiscount' => 1000,
                    'poPrice' => 5000,
                    'price' => 5000,
                    'productCode' => 'Air_mineral',
                    'productDetailID' => 901,
                    'productName' => 'Air mineral',
                    'projectID' => 0,
                    'projectName' => '',
                    'purchaseNumber' => 'PO202603200001',
                    'qty' => 200,
                    'qtyGoods' => 200,
                    'refNum' => 'GR202603250002',
                    'taxID' => 0,
                    'taxName' => '',
                    'taxRate' => 11,
                    'total' => 1108890,
                    'transDate' => '2026-03-25',
                    'uomID' => 4,
                    'uomName' => 'Bottle',
                    'vat' => true,
                    'vatName' => 'PPN',
                    'vatTotal' => 109890,
                    'vatValue' => 109890,
                ],
            ],
            'dueDay' => 30,
            'editedBy' => '',
            'editedDate' => '',
            'editor' => ['fullName' => '', 'username' => ''],
            'imageAttachments' => [],
            'invoiceTotal' => 1158890,
            'isJournalExist' => false,
            'isStockCardExist' => false,
            'linkInvoiceNumEsbGoods' => '',
            'linkProductSalesInvoiceCompany' => '',
            'linkProductSalesInvoiceNum' => '',
            'printData' => ['statusName' => 'New'],
            'purchaseInvoiceDate' => '2026-03-26',
            'purchaseInvoiceDueDate' => '2026-04-25',
            'purchaseInvoiceNum' => self::NUMBER,
            'rate' => 1,
            'refDate' => '2026-03-25',
            'referenceTotal' => 1108890,
            'statusID' => 1,
            'supplierDueDate' => 30,
            'supplierID' => 14,
            'supplierInvoiceNum' => 'INV/SUP/0331',
            'supplierName' => 'PT Sumber Air',
            'unverifiedDetails' => [],
            'vatInvoiceNum' => '010.000-26.00000001',
            ...$overrides,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function writeEnvelope(string $code = 'EC03100000', string $message = 'OK', string $status = 'ok'): array
    {
        return [
            'path' => 'https://stg7.esb.co.id/core-int/purchase/purchase-invoices',
            'timestamp' => '2026-03-26 10:30:00',
            'status' => $status,
            'code' => $code,
            'message' => $message,
            'result' => null,
            'errors' => null,
        ];
    }
}
