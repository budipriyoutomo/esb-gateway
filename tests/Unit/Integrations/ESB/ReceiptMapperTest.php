<?php

namespace Tests\Unit\Integrations\ESB;

use App\Domain\Canonical\ReceiptPayment;
use App\Integrations\ESB\Mappers\ReceiptMapper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\CoreReceipt;

/**
 * Receipt list rows and detail onto the canonical shape ([ESB-062]). The
 * vendor's examples are zero-valued, so 0 / "" are "none"; amounts are the
 * ERP's, kept as sent. The detail has no number, status name or payment
 * name: the number is the one asked for, the names come from the
 * documented ids.
 */
class ReceiptMapperTest extends TestCase
{
    private function mapper(): ReceiptMapper
    {
        return new ReceiptMapper;
    }

    #[Test]
    public function a_list_row_has_the_branch_customer_payment_total_and_status(): void
    {
        $rows = $this->mapper()->summariesFromRows([CoreReceipt::row()]);

        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('esb', $row->provider);
        $this->assertSame(CoreReceipt::NUMBER, $row->number);
        $this->assertSame('2026-11-01', $row->date);
        $this->assertSame('Outlet Kemang', $row->branchName);
        $this->assertSame('PT Sentosa Abadi', $row->customerName);
        $this->assertSame('Credit', $row->paymentName);
        $this->assertSame(1390000.0, $row->total);
        $this->assertSame(1, $row->statusId);
        $this->assertSame('New', $row->statusName);
        $this->assertSame('Jual minyak goreng bekas', $row->notes);
    }

    #[Test]
    public function rows_without_a_number_are_dropped_and_zero_values_are_none(): void
    {
        $rows = $this->mapper()->summariesFromRows([
            CoreReceipt::row(['receiptNum' => '']),
            CoreReceipt::row(['customerName' => '', 'branchName' => '', 'grandTotal' => 'x', 'statusID' => 0, 'statusName' => '']),
            'not a row',
        ]);

        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]->customerName);
        $this->assertNull($rows[0]->branchName);
        $this->assertNull($rows[0]->total);
        $this->assertNull($rows[0]->statusId);
        $this->assertNull($rows[0]->statusName);
    }

    #[Test]
    public function a_status_without_a_name_is_named_from_the_documented_ids(): void
    {
        $rows = $this->mapper()->summariesFromRows([CoreReceipt::row(['statusID' => 38, 'statusName' => ''])]);

        $this->assertSame('Waiting For Approval', $rows[0]->statusName);
    }

    #[Test]
    public function the_detail_takes_the_number_asked_for_and_names_status_and_payment(): void
    {
        $receipt = $this->mapper()->fromDetail(CoreReceipt::detailResult(), CoreReceipt::NUMBER);

        $this->assertNotNull($receipt);
        $this->assertSame('esb', $receipt->provider);
        $this->assertSame(CoreReceipt::NUMBER, $receipt->number);
        $this->assertSame('2026-11-01', $receipt->date);
        $this->assertSame('2026-12-01', $receipt->dueDate);
        $this->assertSame(3, $receipt->branchId);
        $this->assertSame(41, $receipt->customerId);
        $this->assertSame('PT Sentosa Abadi', $receipt->customerName);
        $this->assertSame(2, $receipt->paymentId);
        $this->assertSame('Credit', $receipt->paymentName);
        $this->assertSame(ReceiptPayment::Credit, $receipt->payment());
        $this->assertSame(30, $receipt->creditTermDays);
        $this->assertSame(1, $receipt->currencyId);
        $this->assertSame('Rupiah', $receipt->currencyName);
        $this->assertSame('Rp', $receipt->currencySign);
        $this->assertSame(1.0, $receipt->rate);
        $this->assertNull($receipt->cashAccountNumber);
        $this->assertNull($receipt->cashAccountName);
        $this->assertSame('INV-CUST-77', $receipt->reference);
        $this->assertSame('Jual minyak goreng bekas', $receipt->notes);
        $this->assertSame(1390000.0, $receipt->total);
        $this->assertSame(1, $receipt->statusId);
        $this->assertSame('New', $receipt->statusName);
        $this->assertSame(['https://files.esb.co.id/receipt/rc-1.pdf'], $receipt->attachments);
        $this->assertSame('budi', $receipt->createdBy);
        $this->assertSame('2026-11-01 08:15:00', $receipt->createdAt);
        $this->assertNull($receipt->editedBy);
        $this->assertNull($receipt->authorizedBy);
    }

    #[Test]
    public function the_detail_lines_have_branch_account_description_and_amount_without_placeholders(): void
    {
        $receipt = $this->mapper()->fromDetail(CoreReceipt::detailResult(), CoreReceipt::NUMBER);

        $this->assertNotNull($receipt);
        $this->assertCount(2, $receipt->lines);
        $line = $receipt->lines[1];
        $this->assertSame(5, $line->branchId);
        $this->assertSame('7102', $line->accountNumber);
        $this->assertSame('Pendapatan Sewa', $line->accountName);
        $this->assertSame('Sewa rak', $line->description);
        $this->assertSame(390000.0, $line->amount);
        $this->assertSame([3, 5], $receipt->branchIds());
    }

    #[Test]
    public function a_cash_receipt_names_its_cash_account(): void
    {
        $receipt = $this->mapper()->fromDetail(CoreReceipt::detailResult([
            'paymentID' => 1,
            'receiptCoa' => '1101',
            'receiptCoaDescription' => 'Kas Kemang',
            'creditTerm' => null,
            'customerID' => 0,
            'customerName' => null,
        ]), CoreReceipt::NUMBER);

        $this->assertNotNull($receipt);
        $this->assertSame(ReceiptPayment::Cash, $receipt->payment());
        $this->assertSame('Cash', $receipt->paymentName);
        $this->assertSame('1101', $receipt->cashAccountNumber);
        $this->assertSame('Kas Kemang', $receipt->cashAccountName);
        $this->assertNull($receipt->creditTermDays);
        $this->assertNull($receipt->customerId);
        $this->assertNull($receipt->customerName);
    }

    #[Test]
    public function an_empty_detail_is_none(): void
    {
        $this->assertNull($this->mapper()->fromDetail([], CoreReceipt::NUMBER));
    }
}
