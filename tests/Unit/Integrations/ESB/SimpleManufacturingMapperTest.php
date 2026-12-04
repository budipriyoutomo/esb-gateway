<?php

namespace Tests\Unit\Integrations\ESB;

use App\Domain\Canonical\SimpleManufacturingType;
use App\Integrations\ESB\Mappers\SimpleManufacturingMapper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\CoreSimpleManufacturing;

/**
 * Simple manufacturing list rows and detail onto the canonical shape
 * ([ESB-054]). The vendor's examples are zero-valued, so 0 / "" are "none";
 * quantities and HPP are the ERP's, kept as sent.
 */
class SimpleManufacturingMapperTest extends TestCase
{
    private function mapper(): SimpleManufacturingMapper
    {
        return new SimpleManufacturingMapper;
    }

    #[Test]
    public function a_list_row_has_the_bom_the_branch_and_the_status(): void
    {
        $rows = $this->mapper()->summariesFromRows([CoreSimpleManufacturing::row()]);

        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('esb', $row->provider);
        $this->assertSame(CoreSimpleManufacturing::NUMBER, $row->number);
        $this->assertSame('2026-11-01', $row->date);
        $this->assertSame(2429, $row->bomId);
        $this->assertSame('WIP001', $row->bomCode);
        $this->assertSame('TEPUNG SWEET MIX', $row->bomName);
        $this->assertSame(1, $row->typeId);
        $this->assertSame('Assembly', $row->typeName);
        $this->assertSame(3, $row->branchId);
        $this->assertSame('Outlet Kemang', $row->branchName);
        $this->assertSame(2.5, $row->qty);
        $this->assertSame(1, $row->statusId);
        $this->assertSame('New', $row->statusName);
    }

    #[Test]
    public function rows_without_a_number_are_dropped_and_zero_values_are_none(): void
    {
        $rows = $this->mapper()->summariesFromRows([
            CoreSimpleManufacturing::row(['simpleManufacturingNum' => '']),
            CoreSimpleManufacturing::row(['bomID' => 0, 'bomCode' => '', 'branchID' => 0, 'statusID' => 0, 'manufacturingQty' => 'x']),
            'not a row',
        ]);

        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]->bomId);
        $this->assertNull($rows[0]->bomCode);
        $this->assertNull($rows[0]->branchId);
        $this->assertNull($rows[0]->statusId);
        $this->assertNull($rows[0]->qty);
    }

    #[Test]
    public function the_detail_has_its_locations_people_materials_and_results(): void
    {
        $entry = $this->mapper()->fromDetail(CoreSimpleManufacturing::detailResult());

        $this->assertNotNull($entry);
        $this->assertSame(CoreSimpleManufacturing::NUMBER, $entry->number);
        $this->assertSame(SimpleManufacturingType::Assembly, $entry->type());
        $this->assertSame('Produksi pagi', $entry->notes);
        $this->assertSame('Tepung Sweet Mix', $entry->productName);
        $this->assertSame('SL00048', $entry->productCode);
        $this->assertSame('kg', $entry->uomName);
        $this->assertSame(11, $entry->originLocationId);
        $this->assertSame('Gudang Bahan', $entry->originLocationName);
        $this->assertSame(12, $entry->destinationLocationId);
        $this->assertSame('Gudang Jadi', $entry->destinationLocationName);
        $this->assertSame('Budi Santoso', $entry->createdBy);
        $this->assertSame('2026-11-01 08:15:00', $entry->createdAt);
        $this->assertNull($entry->editedBy);
        $this->assertNull($entry->authorizedBy);
        $this->assertNull($entry->authorizedAt);
        $this->assertNull($entry->stockUsed);

        $this->assertCount(2, $entry->materials);
        $flour = $entry->materials[0];
        $this->assertSame(501, $flour->id);
        $this->assertSame(1051, $flour->productDetailId);
        $this->assertSame('Tepung Terigu', $flour->productName);
        $this->assertSame('BB001', $flour->productCode);
        $this->assertSame('kg', $flour->uomName);
        $this->assertSame(1.2, $flour->formulaQty);
        $this->assertSame(3.0, $flour->qty);
        $this->assertSame(40.0, $flour->stockQty);
        $this->assertSame(15000.0, $flour->hpp);
        // HPP 0 is the ERP's figure, not "none".
        $this->assertSame(0.0, $entry->materials[1]->hpp);

        $this->assertCount(1, $entry->results);
        $result = $entry->results[0];
        $this->assertSame(601, $result->id);
        $this->assertSame(2001, $result->productDetailId);
        $this->assertSame(2.5, $result->qty);
        $this->assertSame('2026-12-01', $result->expiredDate);
        $this->assertNull($result->weightFactor);
    }

    #[Test]
    public function the_person_falls_back_to_the_username(): void
    {
        $entry = $this->mapper()->fromDetail(CoreSimpleManufacturing::detailResult([
            'creatorFullName' => '',
            'authorizedBy' => 'sari',
            'authorizerFullName' => '',
            'authorizedDate' => '2026-11-02 09:00:00',
        ]));

        $this->assertNotNull($entry);
        $this->assertSame('budi', $entry->createdBy);
        $this->assertSame('sari', $entry->authorizedBy);
        $this->assertSame('2026-11-02 09:00:00', $entry->authorizedAt);
    }

    #[Test]
    public function a_disassembly_detail_is_a_disassembly_and_an_unknown_type_is_none(): void
    {
        $disassembly = $this->mapper()->fromDetail(CoreSimpleManufacturing::detailResult(['bomTypeID' => 2, 'bomTypeName' => 'Disassembly']));
        $unknown = $this->mapper()->fromDetail(CoreSimpleManufacturing::detailResult(['bomTypeID' => 9]));

        $this->assertSame(SimpleManufacturingType::Disassembly, $disassembly?->type());
        $this->assertNull($unknown?->type());
    }

    #[Test]
    public function a_detail_without_a_number_is_null(): void
    {
        $this->assertNull($this->mapper()->fromDetail(CoreSimpleManufacturing::detailResult(['simpleManufacturingNum' => ''])));
    }

    #[Test]
    public function the_stock_check_is_read_as_a_flag(): void
    {
        $this->assertTrue($this->mapper()->stockUsedFrom(['isStockHasBeenUsed' => true]));
        $this->assertFalse($this->mapper()->stockUsedFrom(['isStockHasBeenUsed' => false]));
        $this->assertNull($this->mapper()->stockUsedFrom([]));
    }
}
