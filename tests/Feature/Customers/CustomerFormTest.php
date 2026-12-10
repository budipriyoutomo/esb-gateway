<?php

namespace Tests\Feature\Customers;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\MasterData\MasterDataFormTestCase;
use Tests\Fixtures\CoreCustomer;

/**
 * Creating and updating customers ([ESB-074]). The create returns the new
 * id. The ERP's PUT replaces the contacts, branches and bank accounts, so an
 * update sends every row back, each with its own id.
 */
class CustomerFormTest extends MasterDataFormTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('esb.customer_greetings', [1 => 'Bapak', 2 => 'Ibu']);
    }

    protected function resource(): string
    {
        return 'customers';
    }

    protected function prefix(): string
    {
        return 'customer';
    }

    protected function pageComponent(): string
    {
        return 'customers/form';
    }

    protected function recordProp(): string
    {
        return 'customer';
    }

    protected function sampleId(): int
    {
        return CoreCustomer::ID;
    }

    protected function createPath(): string
    {
        return '/customer';
    }

    protected function updatePath(): string
    {
        return '/customer/'.CoreCustomer::ID;
    }

    protected function detailResponse(): array
    {
        return CoreCustomer::detailResponse();
    }

    protected function validInput(): array
    {
        return [
            'name' => 'PT Sentosa Abadi',
            'code' => 'C-041',
            'categoryId' => 2,
            'paymentId' => 2,
            'paymentDueDays' => 30,
            'salesRepId' => 8,
            'receivableCoaNo' => '1103.001',
            'vatSubject' => true,
            'lockVat' => false,
            'npwp' => '01.234.567.8-901.000',
            'taxName' => 'PT Sentosa Abadi Tbk',
            'address' => 'Jl. Sudirman 1',
            'city' => 'Jakarta Selatan',
            'phone1' => '021555000',
            'notes' => '',
            'taxAddress' => ['referMain' => true],
            'pics' => [
                ['id' => null, 'greetingId' => 2, 'name' => 'Rina', 'cellPhone' => '0812000111', 'email' => 'rina@example.test', 'isDefault' => true, 'sendSoEmail' => true, 'active' => true],
            ],
            'branches' => [
                ['id' => null, 'name' => 'Gudang Cikarang', 'active' => true],
            ],
            'banks' => [
                ['id' => null, 'bankName' => 'BCA', 'accountName' => 'PT Sentosa Abadi', 'accountNumber' => '1234567890', 'active' => true],
            ],
        ];
    }

    protected function expectedBody(): array
    {
        return [
            'customerName' => 'PT Sentosa Abadi',
            'customerCode' => 'C-041',
            'customerCategoryID' => 2,
            'paymentID' => 2,
            'paymentDueDays' => 30,
            'salesRepID' => 8,
            'receivableCoaNo' => '1103.001',
            'vatSubject' => 1,
            'lockVAT' => 0,
            'NPWP' => '01.234.567.8-901.000',
            'customerTaxName' => 'PT Sentosa Abadi Tbk',
            'address' => 'Jl. Sudirman 1',
            'city' => 'Jakarta Selatan',
            'phone1' => '021555000',
            'customerTax' => ['flagReferAddress' => 1],
            'customerPic' => [
                ['greetingID' => 2, 'picName' => 'Rina', 'cellPhone' => '0812000111', 'email' => 'rina@example.test', 'flagDefault' => 1, 'flagSendingSOEmail' => 1, 'flagActive' => 1],
            ],
            'customerBranch' => [
                ['branchName' => 'Gudang Cikarang', 'flagActive' => 1],
            ],
            'customerBank' => [
                ['bankName' => 'BCA', 'bankAccountName' => 'PT Sentosa Abadi', 'bankAccountNumber' => '1234567890', 'flagActive' => 1],
            ],
        ];
    }

    protected function createResult(): mixed
    {
        return ['customerID' => 77];
    }

    protected function createdLanding(): string
    {
        return route('customers.show', 77);
    }

    protected function invalidInputs(): array
    {
        $pic = $this->validInput()['pics'][0];

        return [
            [['name' => ''], 'name'],
            [['name' => str_repeat('a', 51)], 'name'],
            [['paymentId' => 3], 'paymentId'],
            [['paymentDueDays' => 0], 'paymentDueDays'],
            // At least one contact, exactly one of them the default.
            [['pics' => []], 'pics'],
            [['pics' => [$pic, $pic]], 'pics'],
            // Only a greeting the gateway knows (config esb.customer_greetings).
            [['pics' => [[...$pic, 'greetingId' => 9]]], 'pics.0.greetingId'],
            [['pics' => [[...$pic, 'email' => 'not-an-email']]], 'pics.0.email'],
            // The ERP's own check is stricter than RFC: no address without a domain dot, no lists.
            [['pics' => [[...$pic, 'email' => 'rina@example']]], 'pics.0.email'],
            [['pics' => [[...$pic, 'email' => 'a@b.com; c@d.com']]], 'pics.0.email'],
            [['branches' => [['id' => null, 'name' => '', 'active' => true]]], 'branches.0.name'],
            [['taxAddress' => ['referMain' => false, 'address' => str_repeat('a', 201)]], 'taxAddress.address'],
        ];
    }

    protected function vendorFieldError(): array
    {
        return ['customerName', 'name'];
    }

    #[Test]
    public function the_form_offers_the_configured_greetings(): void
    {
        Http::fake();

        $this->actingAs($this->manager())
            ->get(route('customers.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('greetings', [['value' => 1, 'label' => 'Bapak'], ['value' => 2, 'label' => 'Ibu']]));
    }

    #[Test]
    public function a_contact_may_keep_the_erp_s_own_no_email_placeholder(): void
    {
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = $request->data();

            return Http::response($this->envelope($this->updatePath()));
        });

        $input = $this->validInput();
        $input['pics'][0]['email'] = '_@_._';

        $this->actingAs($this->manager())
            ->put(route('customers.update', CoreCustomer::ID), $input)
            ->assertSessionHasNoErrors();

        // Sent as no email: the ERP refuses "_@_._" on a write.
        $this->assertArrayNotHasKey('email', $sent[0]['customerPic'][0]);
    }

    #[Test]
    public function an_update_sends_every_row_back_with_its_own_id_and_a_separate_tax_address(): void
    {
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = $request->data();

            return Http::response($this->envelope($this->updatePath()));
        });

        $input = $this->validInput();
        $input['pics'][0]['id'] = 11;
        $input['pics'][] = ['id' => null, 'greetingId' => 1, 'name' => 'Budi', 'cellPhone' => null, 'email' => null, 'isDefault' => false, 'sendSoEmail' => false, 'active' => false];
        $input['branches'][0]['id'] = 21;
        $input['banks'][0]['id'] = 31;
        $input['taxAddress'] = ['referMain' => false, 'address' => 'Jl. Thamrin 9', 'city' => 'Jakarta Pusat', 'zipCode' => '10350'];

        $this->actingAs($this->manager())
            ->put(route('customers.update', CoreCustomer::ID), $input)
            ->assertSessionHasNoErrors();

        $body = $sent[0];
        $this->assertSame(['flagReferAddress' => 0, 'addressTax' => 'Jl. Thamrin 9', 'cityTax' => 'Jakarta Pusat', 'zipCodeTax' => '10350'], $body['customerTax']);
        $this->assertSame([
            ['picCustomerID' => 11, 'greetingID' => 2, 'picName' => 'Rina', 'cellPhone' => '0812000111', 'email' => 'rina@example.test', 'flagDefault' => 1, 'flagSendingSOEmail' => 1, 'flagActive' => 1],
            ['greetingID' => 1, 'picName' => 'Budi', 'flagDefault' => 0, 'flagSendingSOEmail' => 0, 'flagActive' => 0],
        ], $body['customerPic']);
        $this->assertSame(21, $body['customerBranch'][0]['customerBranchID']);
        $this->assertSame(31, $body['customerBank'][0]['customerBankID']);
    }
}
