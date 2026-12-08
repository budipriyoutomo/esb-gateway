<?php

namespace Tests\Feature\Customers;

use App\Models\AuditLog;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\MasterData\MasterDataWriteTestCase;
use Tests\Fixtures\CoreCustomer;

/**
 * Deleting and restoring customers ([ESB-074]). A delete is preceded by
 * POST .../validation-before-delete, which saves nothing and lists the
 * unfinished sales documents that still name the customer.
 */
class CustomerWriteTest extends MasterDataWriteTestCase
{
    protected function resource(): string
    {
        return 'customers';
    }

    protected function upstreamPath(): string
    {
        return '/customer/'.CoreCustomer::ID;
    }

    protected function sampleId(): int
    {
        return CoreCustomer::ID;
    }

    protected function prefix(): string
    {
        return 'customer';
    }

    protected function operations(): array
    {
        return [
            'delete' => ['DELETE', 'DELETE', ''],
            'restore' => ['PATCH', 'PATCH', '/restore'],
        ];
    }

    /**
     * The pre-check answers "nothing blocks it"; everything else is the write.
     */
    protected function fakeUpstream(Closure $write): void
    {
        Http::fake(fn (Request $request) => str_ends_with($request->url(), '/validation-before-delete')
            ? Http::response($this->envelope(null))
            : $write($request));
    }

    #[Test]
    public function a_customer_named_by_unfinished_sales_documents_is_not_deleted(): void
    {
        Http::fake([
            '*/validation-before-delete' => Http::response($this->envelope(['Sales Order' => ['SO-2026-0001', 'SO-2026-0002']])),
            '*' => Http::response($this->envelope()),
        ]);

        $this->send('delete')
            ->assertRedirect(route('customers.show', CoreCustomer::ID))
            ->assertSessionHas('inertia.flash_data.toast.message', 'Sample is still in use, so the ERP will not delete it.');

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function customers_cannot_be_deactivated_here(): void
    {
        $this->assertFalse(app('router')->has('customers.deactivate'));
    }
}
