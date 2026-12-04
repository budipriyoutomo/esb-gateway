<?php

namespace Tests\Unit\Integrations\ESB;

use App\Integrations\ESB\Mappers\IntercashMapper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\CoreIntercash;

/**
 * Intercash list rows and detail onto the canonical shape ([ESB-066]).
 * Amounts, totals and rates are the ERP's, kept as sent; 0 / "" ids and
 * texts are "none".
 */
class IntercashMapperTest extends TestCase
{
    private function mapper(): IntercashMapper
    {
        return new IntercashMapper;
    }

    #[Test]
    public function a_list_row_has_both_sides_the_amount_and_the_status(): void
    {
        $rows = $this->mapper()->summariesFromRows([CoreIntercash::row()]);

        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('esb', $row->provider);
        $this->assertSame(CoreIntercash::NUMBER, $row->number);
        $this->assertSame('2026-11-01', $row->date);
        $this->assertSame(3, $row->sourceBranchId);
        $this->assertSame('Outlet Kemang', $row->sourceBranchName);
        $this->assertSame('1101', $row->sourceAccountNumber);
        $this->assertSame(5, $row->destinationBranchId);
        $this->assertSame('Outlet Senopati', $row->destinationBranchName);
        $this->assertSame('1102', $row->destinationAccountNumber);
        $this->assertSame(2500000.0, $row->sourceTotal);
        $this->assertSame(1, $row->statusId);
        $this->assertSame('New', $row->statusName);
        $this->assertSame('Setor kas kecil', $row->notes);
    }

    #[Test]
    public function rows_without_a_number_are_dropped_and_zero_values_are_none(): void
    {
        $rows = $this->mapper()->summariesFromRows([
            CoreIntercash::row(['intercashNum' => '']),
            CoreIntercash::row(['destinationBranchID' => 0, 'destinationBranchName' => '', 'sourceTotal' => 'x', 'additionalInfo' => '']),
            'not a row',
        ]);

        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]->destinationBranchId);
        $this->assertNull($rows[0]->destinationBranchName);
        $this->assertNull($rows[0]->sourceTotal);
        $this->assertNull($rows[0]->notes);
    }

    #[Test]
    public function the_detail_has_both_sides_with_currency_rate_and_total(): void
    {
        $intercash = $this->mapper()->fromDetail(CoreIntercash::detailResult());

        $this->assertNotNull($intercash);
        $this->assertSame(CoreIntercash::NUMBER, $intercash->number);
        $this->assertSame(2500000.0, $intercash->amount);
        $this->assertSame('Kas Kemang', $intercash->sourceAccountName);
        $this->assertSame(1, $intercash->sourceCurrencyId);
        $this->assertSame('Rp', $intercash->sourceCurrencySign);
        $this->assertSame(1.0, $intercash->sourceRate);
        $this->assertSame(2500000.0, $intercash->sourceTotal);
        $this->assertSame('Bank BCA Senopati', $intercash->destinationAccountName);
        $this->assertSame(1, $intercash->destinationCurrencyId);
        $this->assertSame('Rp', $intercash->destinationCurrencySign);
        $this->assertSame(1.0, $intercash->destinationRate);
        $this->assertSame(2490000.0, $intercash->destinationTotal);
    }

    #[Test]
    public function the_detail_has_other_expenses_attachments_and_people_by_full_name(): void
    {
        $intercash = $this->mapper()->fromDetail(CoreIntercash::detailResult());

        $this->assertNotNull($intercash);
        $this->assertSame(10000.0, $intercash->otherExpenses);
        $this->assertSame('6201', $intercash->otherExpensesAccountNumber);
        $this->assertSame('Biaya Administrasi Bank', $intercash->otherExpensesAccountName);
        $this->assertSame(['https://files.esb.co.id/intercash/ic-1.jpg'], $intercash->attachments);
        $this->assertSame('Budi Santoso', $intercash->createdBy);
        $this->assertSame('2026-11-01 08:15:00', $intercash->createdAt);
        $this->assertNull($intercash->editedBy);
        $this->assertNull($intercash->authorizedBy);
    }

    #[Test]
    public function a_person_without_a_full_name_is_named_by_username(): void
    {
        $intercash = $this->mapper()->fromDetail(CoreIntercash::detailResult([
            'authorizerName' => '',
            'authorizedBy' => 'sari',
            'authorizedDate' => '2026-11-02 09:00:00',
        ]));

        $this->assertNotNull($intercash);
        $this->assertSame('sari', $intercash->authorizedBy);
        $this->assertSame('2026-11-02 09:00:00', $intercash->authorizedAt);
    }

    #[Test]
    public function a_detail_without_a_number_is_none(): void
    {
        $this->assertNull($this->mapper()->fromDetail(CoreIntercash::detailResult(['intercashNum' => ''])));
    }
}
