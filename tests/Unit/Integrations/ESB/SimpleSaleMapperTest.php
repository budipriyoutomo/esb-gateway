<?php

namespace Tests\Unit\Integrations\ESB;

use App\Domain\Canonical\SimpleSalePayment;
use App\Domain\Canonical\SimpleSaleType;
use App\Integrations\ESB\Mappers\SimpleSaleMapper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\CoreSimpleSale;

/**
 * Simple product sales list rows and detail onto the canonical shape
 * ([ESB-058]). The vendor's examples are zero-valued, so 0 / "" are "none";
 * prices, taxes and totals are the ERP's, kept as sent.
 */
class SimpleSaleMapperTest extends TestCase
{
    private function mapper(): SimpleSaleMapper
    {
        return new SimpleSaleMapper;
    }

    #[Test]
    public function a_list_row_has_the_customer_the_payment_the_total_and_the_status(): void
    {
        $rows = $this->mapper()->summariesFromRows([CoreSimpleSale::row()]);

        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('esb', $row->provider);
        $this->assertSame(CoreSimpleSale::NUMBER, $row->number);
        $this->assertSame('2026-11-01', $row->date);
        $this->assertSame(3, $row->branchId);
        $this->assertSame('Outlet Kemang', $row->branchName);
        $this->assertSame(41, $row->customerId);
        $this->assertSame('PT Sentosa Abadi', $row->customerName);
        $this->assertSame(2, $row->paymentId);
        $this->assertSame('Credit', $row->paymentName);
        $this->assertSame('Rp', $row->currencySign);
        $this->assertSame(1665000.0, $row->total);
        $this->assertSame('010.000-26.00000001', $row->vatInvoiceNumber);
        $this->assertSame(1, $row->statusId);
        $this->assertSame('New', $row->statusName);
        $this->assertSame('Pesanan katering', $row->notes);
    }

    #[Test]
    public function rows_without_a_number_are_dropped_and_zero_values_are_none(): void
    {
        $rows = $this->mapper()->summariesFromRows([
            CoreSimpleSale::row(['simpleProductSalesNum' => '']),
            CoreSimpleSale::row(['customerID' => 0, 'customerName' => '', 'branchID' => 0, 'vatInvoiceNum' => '', 'simpleProductSalesTotal' => 'x']),
            'not a row',
        ]);

        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]->customerId);
        $this->assertNull($rows[0]->customerName);
        $this->assertNull($rows[0]->branchId);
        $this->assertNull($rows[0]->vatInvoiceNumber);
        $this->assertNull($rows[0]->total);
    }

    #[Test]
    public function the_detail_has_the_header_people_and_totals(): void
    {
        $sale = $this->mapper()->fromDetail(CoreSimpleSale::detailResult());

        $this->assertNotNull($sale);
        $this->assertSame(CoreSimpleSale::NUMBER, $sale->number);
        $this->assertSame(1, $sale->typeId);
        $this->assertSame('Goods', $sale->typeName);
        $this->assertSame(SimpleSaleType::Goods, $sale->type());
        $this->assertSame(SimpleSalePayment::Credit, $sale->payment());
        $this->assertSame(11, $sale->locationId);
        $this->assertSame('Gudang Jadi', $sale->locationName);
        $this->assertSame(7, $sale->customerBranchId);
        $this->assertSame('Cabang Kemang', $sale->customerBranchName);
        $this->assertSame('Jl. Kemang Raya 10', $sale->customerAddress);
        $this->assertSame('Rina', $sale->customerPicName);
        $this->assertSame(5, $sale->salesRepId);
        $this->assertSame('Andi', $sale->salesRepName);
        $this->assertNull($sale->cashAccountNumber);
        $this->assertSame(30, $sale->dueDays);
        $this->assertSame(1, $sale->currencyId);
        $this->assertSame(1.0, $sale->rate);
        $this->assertSame('PO-CUST-77', $sale->externalNumber);
        $this->assertSame('Terima kasih', $sale->footNote);
        $this->assertSame(150000.0, $sale->costTotal);
        $this->assertSame(1665000.0, $sale->total);
        $this->assertSame('Budi Santoso', $sale->createdBy);
        $this->assertNull($sale->authorizedBy);
        // An all-empty VAT facility block is no VAT facility.
        $this->assertNull($sale->vat);
    }

    #[Test]
    public function the_lines_are_kept_with_the_erps_figures(): void
    {
        $sale = $this->mapper()->fromDetail(CoreSimpleSale::detailResult());

        $this->assertNotNull($sale);
        $this->assertCount(2, $sale->lines);
        [$first, $second] = $sale->lines;
        $this->assertSame(901, $first->id);
        $this->assertSame(2001, $first->productDetailId);
        $this->assertSame('Nasi Kotak', $first->productName);
        $this->assertSame('pcs', $first->uomName);
        $this->assertSame(100.0, $first->qty);
        $this->assertSame(15000.0, $first->price);
        $this->assertSame(10000.0, $first->discount);
        $this->assertSame(2, $first->taxId);
        $this->assertSame('PPN 11%', $first->taxName);
        $this->assertSame(163900.0, $first->vatAmount);
        $this->assertSame(1490000.0, $first->total);
        $this->assertFalse($first->luxury);
        $this->assertSame('Kotak besar', $first->notes);

        $this->assertNull($second->taxId);
        $this->assertNull($second->taxName);
        $this->assertTrue($second->luxury);
        $this->assertNull($second->notes);
    }

    #[Test]
    public function costs_without_an_account_are_dropped(): void
    {
        $sale = $this->mapper()->fromDetail(CoreSimpleSale::detailResult());

        $this->assertNotNull($sale);
        $this->assertCount(1, $sale->costs);
        $this->assertSame(801, $sale->costs[0]->id);
        $this->assertSame('6101', $sale->costs[0]->accountNumber);
        $this->assertSame('Biaya Kirim', $sale->costs[0]->accountName);
        $this->assertSame(150000.0, $sale->costs[0]->amount);
        $this->assertSame('Ongkir', $sale->costs[0]->notes);
    }

    #[Test]
    public function a_cash_sale_carries_its_cash_account_and_a_vat_facility_is_kept(): void
    {
        $sale = $this->mapper()->fromDetail(CoreSimpleSale::detailResult([
            'paymentID' => 1,
            'paymentName' => 'Cash',
            'coaNo' => '1101',
            'coaName' => 'Kas Kecil',
            'simpleProductSalesVat' => ['additionalInfoID' => 3, 'facilityStampID' => 0, 'statusCode' => '01', 'transactionTypeCode' => '07'],
        ]));

        $this->assertNotNull($sale);
        $this->assertSame(SimpleSalePayment::Cash, $sale->payment());
        $this->assertSame('1101', $sale->cashAccountNumber);
        $this->assertSame('Kas Kecil', $sale->cashAccountName);
        $this->assertNotNull($sale->vat);
        $this->assertSame('01', $sale->vat->statusCode);
        $this->assertSame('07', $sale->vat->transactionTypeCode);
        $this->assertSame(3, $sale->vat->additionalInfoId);
        $this->assertNull($sale->vat->facilityStampId);
    }

    #[Test]
    public function a_detail_without_a_number_is_none(): void
    {
        $this->assertNull($this->mapper()->fromDetail(CoreSimpleSale::detailResult(['simpleProductSalesNum' => ''])));
        $this->assertNull($this->mapper()->fromDetail([]));
    }
}
