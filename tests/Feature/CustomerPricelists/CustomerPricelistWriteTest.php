<?php

namespace Tests\Feature\CustomerPricelists;

use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\MasterData\MasterDataWriteTestCase;
use Tests\Fixtures\CoreCustomerPricelist;

/**
 * Deleting a customer price ([ESB-070], S2). The vendor documents no
 * pre-check, deactivate or restore.
 */
class CustomerPricelistWriteTest extends MasterDataWriteTestCase
{
    protected function resource(): string
    {
        return 'customer-pricelists';
    }

    protected function upstreamPath(): string
    {
        return '/customer-pricelist/'.CoreCustomerPricelist::ID;
    }

    protected function sampleId(): int
    {
        return CoreCustomerPricelist::ID;
    }

    protected function prefix(): string
    {
        return 'customer-pricelist';
    }

    protected function operations(): array
    {
        return [
            'delete' => ['DELETE', 'DELETE', ''],
        ];
    }

    #[Test]
    public function customer_prices_cannot_be_deactivated_or_restored_here(): void
    {
        $this->assertFalse(app('router')->has('customer-pricelists.deactivate'));
        $this->assertFalse(app('router')->has('customer-pricelists.restore'));
    }
}
