<?php

namespace Tests\Unit\Integrations\ESB;

use App\Domain\Canonical\CustomerPricelistDraft;
use App\Domain\Canonical\PricelistDraftLine;
use App\Integrations\ESB\Mappers\CustomerPricelistMapper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\CoreCustomerPricelist;

class CustomerPricelistMapperTest extends TestCase
{
    #[Test]
    public function a_row_maps_onto_an_entry(): void
    {
        $entry = (new CustomerPricelistMapper)->entryFromRow(CoreCustomerPricelist::row());

        $this->assertSame('esb', $entry->provider);
        $this->assertSame(CoreCustomerPricelist::ID, $entry->id);
        $this->assertSame('PT Serlok Mulyosari', $entry->customerName);
        $this->assertSame('SL00048', $entry->productCode);
        $this->assertSame('Nata de Coco', $entry->productName);
        $this->assertSame('PCS', $entry->unit);
        $this->assertSame('IDR', $entry->currencyName);
        $this->assertSame(12500.5, $entry->price);
        $this->assertSame('2026-11-01', $entry->priceDate);
        $this->assertSame('2026-12-31', $entry->expireDate);
    }

    #[Test]
    public function empty_and_missing_values_are_null_not_a_crash(): void
    {
        $entry = (new CustomerPricelistMapper)->entryFromRow(['ID' => 0, 'expireDate' => '', 'price' => 'abc']);

        $this->assertNull($entry->id);
        $this->assertNull($entry->customerName);
        $this->assertNull($entry->expireDate);
        $this->assertNull($entry->price);
    }

    #[Test]
    public function the_detail_takes_its_id_from_the_path(): void
    {
        $pricelist = (new CustomerPricelistMapper)->fromDetail(CoreCustomerPricelist::ID, CoreCustomerPricelist::detail());

        $this->assertNotNull($pricelist);
        $this->assertSame(CoreCustomerPricelist::ID, $pricelist->id);
        $this->assertSame(7, $pricelist->customerId);
        $this->assertSame(1051, $pricelist->productDetailId);
        $this->assertSame(1, $pricelist->currencyId);
        $this->assertSame('admin', $pricelist->createdBy);
        $this->assertNull($pricelist->editedBy);
        $this->assertNull($pricelist->active);
    }

    #[Test]
    public function a_detail_without_a_product_is_no_record(): void
    {
        $this->assertNull((new CustomerPricelistMapper)->fromDetail(5, CoreCustomerPricelist::detail(['productDetailID' => 0])));
        $this->assertNull((new CustomerPricelistMapper)->fromDetail(5, []));
    }

    #[Test]
    public function a_create_sends_every_line_as_form_detail(): void
    {
        $body = (new CustomerPricelistMapper)->createRequestFrom(new CustomerPricelistDraft(
            customerId: 7,
            currencyId: 1,
            priceDate: '2026-11-01',
            expireDate: '2026-12-31',
            lines: [new PricelistDraftLine(1051, 12500.5), new PricelistDraftLine(1052, 0)],
        ));

        $this->assertSame([
            'customerID' => 7,
            'currencyID' => 1,
            'priceDate' => '2026-11-01',
            'expireDate' => '2026-12-31',
            'formDetail' => [
                ['productDetailID' => 1051, 'price' => 12500.5],
                ['productDetailID' => 1052, 'price' => 0],
            ],
        ], $body);
    }

    #[Test]
    public function an_update_sends_its_one_line_flat(): void
    {
        $body = (new CustomerPricelistMapper)->updateRequestFrom(new CustomerPricelistDraft(
            customerId: 7,
            currencyId: 1,
            priceDate: '2026-11-01',
            expireDate: '2026-12-31',
            lines: [new PricelistDraftLine(1051, 13000)],
        ));

        $this->assertSame([
            'customerID' => 7,
            'currencyID' => 1,
            'priceDate' => '2026-11-01',
            'expireDate' => '2026-12-31',
            'productDetailID' => 1051,
            'price' => 13000,
        ], $body);
    }

    #[Test]
    public function a_whole_price_is_sent_as_an_integer(): void
    {
        // The ESB refuses `"price":19000.0` -- what json_encode makes of a
        // float -- with "invalid JSON syntax please check your payload"
        // (production, 2026-12-14). A master sync reads prices as floats.
        $draft = new CustomerPricelistDraft(
            customerId: 1,
            currencyId: 1,
            priceDate: '2026-10-01',
            expireDate: '2026-12-07',
            lines: [new PricelistDraftLine(1129, 19000.0)],
        );

        $create = (new CustomerPricelistMapper)->createRequestFrom($draft);
        $update = (new CustomerPricelistMapper)->updateRequestFrom($draft);

        $this->assertSame(19000, $create['formDetail'][0]['price']);
        $this->assertSame(19000, $update['price']);
        $this->assertStringContainsString('"price":19000}', (string) json_encode($create));
    }

    #[Test]
    public function a_fractional_price_stays_a_fraction(): void
    {
        $this->assertSame(12500.5, (new PricelistDraftLine(1051, 12500.5))->price);
    }
}
