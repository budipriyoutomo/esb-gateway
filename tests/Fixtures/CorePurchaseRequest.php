<?php

namespace Tests\Fixtures;

/**
 * ESB Core purchase request list and detail responses, in the shape the
 * existing purchase request tests use (PurchaseRequestListTest,
 * PurchaseRequestDetailTest).
 */
final class CorePurchaseRequest
{
    use EsbEnvelope;

    public const PATH = '/purchase/purchase-request';

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    public static function listResponse(array $rows, int $count, int $page = 1, int $limit = 100): array
    {
        return self::paginated(self::PATH, $rows, $count, $page, $limit);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function row(string $number, array $overrides = []): array
    {
        return array_merge([
            'additionalInfo' => 'Restock bar',
            'branchID' => 3,
            'branchName' => 'Outlet Senopati',
            'createdDate' => '2026-03-26 09:15:00',
            'purchaseRequestDate' => '2026-03-26',
            'purchaseRequestNum' => $number,
            'requestTemplateID' => 7,
            'requestTemplateName' => 'Weekly bar',
            'requiredDate' => '2026-03-28',
            'statusID' => 2,
            'statusName' => 'Authorized',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides  merged into the result
     * @param  array<string, mixed>  $lineOverrides  merged into the one line
     * @return array<string, mixed>
     */
    public static function detailResponse(string $number, array $overrides = [], array $lineOverrides = []): array
    {
        return self::envelope(self::PATH.'/'.$number, array_merge([
            'additionalInfo' => 'Restock bar',
            'authorizedBy' => '7',
            'authorizedByName' => 'Budi',
            'authorizedDate' => '2026-03-26 11:00:00',
            'branchID' => 3,
            'branchName' => 'Outlet Senopati',
            'costCenterID' => 0,
            'costCenterName' => '',
            'createdBy' => '12',
            'createdByName' => 'Andi',
            'createdDate' => '2026-03-26 09:15:00',
            'editedBy' => '',
            'editedByName' => '',
            'editedDate' => '',
            'imageAttachments' => [],
            'isTemplate' => false,
            'projectID' => 0,
            'projectName' => '',
            'purchaseNums' => [],
            'purchaseRequestDate' => '2026-03-26',
            'purchaseRequestDetails' => [
                array_merge([
                    'maxBranchProductQty' => 50,
                    'minBranchProductQty' => 10,
                    'notes' => '',
                    'productCode' => 'Air_mineral',
                    'productDetailID' => 901,
                    'productID' => 75,
                    'productName' => 'Air mineral',
                    'qty' => 24,
                    'requestProcessID' => 1,
                    'requestTemplateDetailName' => 'Drinks',
                    'requestTemplateID' => '7',
                    'stock' => 6,
                    'suggestionQty' => 20,
                    'uomName' => 'Bottle',
                ], $lineOverrides),
            ],
            'purchaseRequestNum' => $number,
            'requestTemplateID' => 7,
            'requiredDate' => '2026-03-28',
            'statusID' => 2,
            'statusName' => 'Authorized',
            'transferNums' => [],
        ], $overrides));
    }
}
