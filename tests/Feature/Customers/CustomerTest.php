<?php

namespace Tests\Feature\Customers;

use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\MasterData\ReadOnlyMasterDataTestCase;
use Tests\Fixtures\CoreCustomer;

/**
 * ESB Core customers, list and detail ([ESB-074]).
 */
class CustomerTest extends ReadOnlyMasterDataTestCase
{
    protected function resource(): string
    {
        return 'customers';
    }

    protected function listPath(): string
    {
        return '/customer';
    }

    protected function detailPath(): string
    {
        return '/customer';
    }

    protected function sampleId(): int
    {
        return CoreCustomer::ID;
    }

    protected function idField(): string
    {
        return 'customerID';
    }

    protected function operation(): string
    {
        return 'customer';
    }

    protected function listProp(): string
    {
        return 'customers';
    }

    protected function detailProp(): string
    {
        return 'customer';
    }

    protected function listResponse(int $count = 1, int $page = 1): array
    {
        return CoreCustomer::listResponse($count, $page);
    }

    protected function detailResponse(array $overrides = []): array
    {
        return CoreCustomer::detailResponse($overrides);
    }

    protected function filterCase(): array
    {
        // The vendor documents no free-text search; the gateway's search is
        // the name filter.
        return [
            ['search' => 'sentosa', 'flagActive' => 1],
            ['search' => 'sentosa', 'flagActive' => 1],
            'customerName=sentosa&flagActive=1',
        ];
    }

    #[Test]
    public function list_rows_carry_code_name_category_and_contact(): void
    {
        Http::fake(['*' => Http::response(CoreCustomer::listResponse())]);

        $this->actingAs($this->operator())
            ->get(route('customers.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('customers.0.id', CoreCustomer::ID)
                ->where('customers.0.code', 'C-041')
                ->where('customers.0.name', 'PT Sentosa Abadi')
                ->where('customers.0.categoryName', 'Corporate')
                ->where('customers.0.picName', 'Rina')
                ->where('customers.0.paymentDueDays', 30)
                ->where('customers.0.active', true));
    }

    #[Test]
    public function the_detail_carries_contacts_branches_banks_and_the_tax_address(): void
    {
        config()->set('esb.customer_greetings', [1 => 'Bapak', 2 => 'Ibu']);
        Http::fake(['*' => Http::response(CoreCustomer::detailResponse())]);

        $this->actingAs($this->operator())
            ->get(route('customers.show', CoreCustomer::ID))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('customer.code', 'C-041')
                ->where('customer.paymentId', 2)
                ->where('customer.salesRepId', 8)
                ->where('customer.receivableCoaNo', '1103.001')
                ->where('customer.vatSubject', true)
                ->where('customer.lockVat', false)
                ->where('customer.taxAddress.referMain', false)
                ->where('customer.taxAddress.city', 'Jakarta Pusat')
                ->where('customer.pics.0.id', 11)
                ->where('customer.pics.0.greetingId', 2)
                ->where('customer.pics.0.name', 'Rina')
                ->where('customer.pics.0.isDefault', true)
                ->where('customer.branches.0.name', 'Gudang Cikarang')
                ->where('customer.banks.0.accountNumber', '1234567890')
                ->where('greetings', [['value' => 1, 'label' => 'Bapak'], ['value' => 2, 'label' => 'Ibu']]));
    }
}
