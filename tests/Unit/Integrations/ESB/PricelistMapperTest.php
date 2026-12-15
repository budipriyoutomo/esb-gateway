<?php

namespace Tests\Unit\Integrations\ESB;

use App\Domain\Canonical\PricelistDraft;
use App\Domain\Canonical\PricelistDraftLine;
use App\Integrations\ESB\Mappers\PricelistMapper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\CorePricelist;

class PricelistMapperTest extends TestCase
{
    #[Test]
    public function an_active_row_maps_onto_an_entry(): void
    {
        $entry = (new PricelistMapper)->entryFromRow(CorePricelist::row());

        $this->assertSame(812, $entry->rowId);
        $this->assertSame('PL202603010004', $entry->pricelistNumber);
        $this->assertSame('Beras Premium', $entry->productName);
        $this->assertSame(501, $entry->productDetailId);
        $this->assertSame('KG', $entry->unit);
        $this->assertSame('PT Sumber Pangan', $entry->supplierName);
        $this->assertSame('IDR', $entry->currencyName);
        $this->assertSame(14500.0, $entry->price);
        $this->assertSame('2026-03-01', $entry->priceDate);
        $this->assertNull($entry->expireDate);
        $this->assertTrue($entry->branches->all);
        $this->assertSame([], $entry->branches->names);
    }

    #[Test]
    public function specific_branches_are_named_and_an_unknown_scope_is_null(): void
    {
        $mapper = new PricelistMapper;

        $specific = $mapper->tempSummaryFromRow(CorePricelist::tempRow());
        $odd = $mapper->entryFromRow(CorePricelist::row(['applicableBranch' => ['type' => 'SOME']]));
        $missing = $mapper->entryFromRow(CorePricelist::row(['applicableBranch' => null]));

        $this->assertFalse($specific->branches->all);
        $this->assertSame(['Jakarta Pusat'], $specific->branches->names);
        $this->assertNull($odd->branches->all);
        $this->assertNull($missing->branches->all);
    }

    #[Test]
    public function a_temporary_row_carries_its_status(): void
    {
        $summary = (new PricelistMapper)->tempSummaryFromRow(CorePricelist::tempRow());

        $this->assertSame(CorePricelist::TEMP_NUMBER, $summary->number);
        $this->assertSame(38, $summary->statusId);
        $this->assertSame('Waiting For Approval', $summary->statusName);
        $this->assertSame('2026-06-30', $summary->expireDate);
    }

    #[Test]
    public function the_temporary_detail_carries_its_lines_and_audit(): void
    {
        $pricelist = (new PricelistMapper)->tempFromDetail(CorePricelist::tempDetailResponse()['result']);

        $this->assertNotNull($pricelist);
        $this->assertSame(10, $pricelist->supplierId);
        $this->assertCount(1, $pricelist->lines);
        $this->assertSame(15000.0, $pricelist->lines[0]->price);
        $this->assertSame(14500.0, $pricelist->lines[0]->lastPrice);
        $this->assertSame('budi', $pricelist->createdBy);
        $this->assertNull($pricelist->rejectedBy);
    }

    #[Test]
    public function a_temporary_detail_without_a_number_is_none(): void
    {
        $this->assertNull((new PricelistMapper)->tempFromDetail(['pricelistNum' => '']));
    }

    #[Test]
    public function a_price_detail_maps_onto_an_entry_with_the_id_asked_for(): void
    {
        $mapper = new PricelistMapper;

        $entry = $mapper->priceFromDetail(77, [
            'supplierID' => 10, 'supplierName' => 'PT Sumber Pangan', 'currencyID' => 1, 'currencyName' => 'IDR',
            'productDetailID' => 501, 'productCode' => 'BB-001', 'productName' => 'Beras Premium', 'unitName' => 'KG',
            'price' => 14500, 'priceDate' => '2026-03-01', 'expireDate' => '2026-06-30',
            'applicableBranch' => ['type' => 'ALL', 'branches' => []],
        ]);

        $this->assertNotNull($entry);
        $this->assertSame(77, $entry->rowId);
        $this->assertSame(501, $entry->productDetailId);
        $this->assertSame(10, $entry->supplierId);
        $this->assertSame(1, $entry->currencyId);
        $this->assertSame('KG', $entry->unit);
        $this->assertNull($mapper->priceFromDetail(77, ['productDetailID' => 0]));
    }

    #[Test]
    public function a_price_update_body_is_flat(): void
    {
        $body = (new PricelistMapper)->priceRequestFrom(new PricelistDraft(
            supplierId: 10, currencyId: 1, priceDate: '2026-03-01', expireDate: '2026-06-30', branchIds: [3],
            lines: [new PricelistDraftLine(501, 15000.5)],
        ));

        $this->assertSame([
            'supplierID' => 10,
            'currencyID' => 1,
            'productDetailID' => 501,
            'price' => 15000.5,
            'priceDate' => '2026-03-01',
            'expireDate' => '2026-06-30',
            'branchIDs' => [3],
        ], $body);
    }

    #[Test]
    public function a_whole_price_is_sent_as_an_integer(): void
    {
        $draft = new PricelistDraft(
            supplierId: 10, currencyId: 1, priceDate: '2026-03-01', expireDate: '2026-06-30', branchIds: [3],
            lines: [new PricelistDraftLine(501, 15000.0)],
        );

        $this->assertSame(15000, (new PricelistMapper)->priceRequestFrom($draft)['price']);
        $this->assertSame(15000, (new PricelistMapper)->requestFrom($draft)['pricelistDetails'][0]['price']);
    }

    #[Test]
    public function a_create_body_sends_the_expire_date_as_rfc3339_and_the_price_date_as_a_date(): void
    {
        // As the ESB Core web app posts it: {"priceDate":"2026-12-15",
        // "expireDate":"2026-12-15T00:00:00Z",...}. A bare-date expireDate is
        // refused as "invalid JSON syntax"; an RFC3339 priceDate as
        // "PricelistRequest.PriceDate: priceDate does not implement
        // 'YYYY-MM-DD' date format" (production, 2026-12-15).
        $body = (new PricelistMapper)->requestFrom(new PricelistDraft(
            supplierId: 74, currencyId: 1, priceDate: '2026-10-01', expireDate: '2026-12-31', branchIds: [],
            lines: [new PricelistDraftLine(386, 50000)],
        ));

        $this->assertSame('2026-10-01', $body['priceDate']);
        $this->assertSame('2026-12-31T00:00:00Z', $body['expireDate']);
    }
}
