<?php

namespace Tests\Feature\Finance;

use App\Authorization\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreReceipt;

/**
 * Receipt attachments ([ESB-065], S4): POST .../attachment (not PATCH) with
 * the files under one field, esb.invoke + receipts.manage, one attempt, the
 * receipt's lock, an audit row with each file's name, size and SHA-256. The
 * upload keeps only the "existing" URLs it is sent, whose format is not
 * documented: files are attached only while there are none. The vendor has
 * no delete.
 */
class ReceiptAttachmentTest extends FinanceTestCase
{
    private const ATTACHMENT_URL = 'https://stg7.esb.co.id/core-int/receipt/'.CoreReceipt::NUMBER.'/attachment';

    private function manager(): User
    {
        return $this->userWithRole(Role::IntegrationOperator, 'receipts.manage');
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('bukti setor.pdf', "%PDF-1.7\n rest");
    }

    /**
     * @param  list<UploadedFile>|null  $files
     */
    private function upload(?array $files = null, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())
            ->post(route('receipts.attachments.store', CoreReceipt::NUMBER), ['files' => $files ?? [$this->pdf()]]);
    }

    /**
     * @param  list<string>  $sent  "METHOD URL" of every request.
     */
    private function fakeUpstream(array &$sent, int $attachments = 0): void
    {
        Http::fake(function (Request $request) use (&$sent, $attachments) {
            $sent[] = $request->method().' '.$request->url();

            return $request->method() === 'GET'
                ? Http::response(CoreReceipt::detail(['imageAttachments' => array_map(
                    static fn (int $i): string => 'https://cdn.example.test/'.$i.'.pdf',
                    $attachments === 0 ? [] : range(1, $attachments),
                )]))
                : Http::response(CoreReceipt::write(result: []));
        });
    }

    #[Test]
    public function attachments_need_esb_invoke_and_the_manage_permission(): void
    {
        Http::fake();

        $this->upload(user: $this->userWithRole(Role::IntegrationOperator, 'receipts.approve'))->assertForbidden();
        $this->upload(user: $this->userWithRole(Role::Viewer, 'receipts.manage'))->assertForbidden();

        Http::assertNothingSent();
    }

    #[Test]
    public function files_are_posted_once_under_one_field_and_audited(): void
    {
        $sent = [];
        $this->fakeUpstream($sent);
        $manager = $this->manager();

        $this->upload(user: $manager)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('receipts.show', CoreReceipt::NUMBER))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $this->assertSame(['POST '.self::ATTACHMENT_URL], array_values(array_filter($sent, static fn (string $line): bool => ! str_starts_with($line, 'GET '))));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->hasFile('files', "%PDF-1.7\n rest", 'bukti setor.pdf'));

        $audit = AuditLog::query()->sole();
        $this->assertSame('receipt.attachments-uploaded', $audit->action);
        $this->assertSame($manager->id, $audit->actor_id);
        $this->assertSame(CoreReceipt::NUMBER, $audit->metadata['number']);
        $this->assertSame(['bukti setor.pdf'], array_column($audit->metadata['files'], 'filename'));
        $this->assertSame(hash('sha256', "%PDF-1.7\n rest"), $audit->metadata['files'][0]['sha256']);
    }

    #[Test]
    public function an_upload_that_would_drop_the_current_attachments_is_not_sent(): void
    {
        $sent = [];
        $this->fakeUpstream($sent, attachments: 2);

        $this->upload()
            ->assertRedirect(route('receipts.show', CoreReceipt::NUMBER))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertNotContains('POST '.self::ATTACHMENT_URL, $sent);
        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function a_file_of_another_type_or_too_many_never_reach_the_esb(): void
    {
        Http::fake();

        $this->upload([UploadedFile::fake()->createWithContent('nota.docx', "PK\x03\x04 rest")])->assertSessionHasErrors('files.0');
        $this->upload([UploadedFile::fake()->create('big.pdf', 2049, 'application/pdf')])->assertSessionHasErrors('files.0');
        $this->upload(array_map(fn (): UploadedFile => $this->pdf(), range(1, 6)))->assertSessionHasErrors('files');
        $this->upload([])->assertSessionHasErrors('files');

        Http::assertNothingSent();
    }

    #[Test]
    public function an_unconfirmed_upload_is_audited_once(): void
    {
        $writes = 0;
        Http::fake(function (Request $request) use (&$writes) {
            if ($request->method() === 'GET') {
                return Http::response(CoreReceipt::detail(['imageAttachments' => []]));
            }

            $writes++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->upload()->assertSessionHas('inertia.flash_data.unconfirmedWrite.reference');

        $this->assertSame(1, $writes);

        $audit = AuditLog::query()->sole();
        $this->assertSame('receipt.write-unconfirmed', $audit->action);
        $this->assertSame('attach', $audit->metadata['operation']);
    }

    #[Test]
    public function an_upload_shares_the_receipts_write_lock(): void
    {
        $sent = [];
        $this->fakeUpstream($sent);

        $lock = Cache::lock('receipt-write:'.CoreReceipt::NUMBER, 60);
        $lock->get();

        try {
            $this->upload()->assertSessionHas('inertia.flash_data.toast.type', 'warning');
        } finally {
            $lock->release();
        }

        $this->assertNotContains('POST '.self::ATTACHMENT_URL, $sent);
    }

    #[Test]
    public function the_vendor_has_no_way_to_remove_them(): void
    {
        $this->assertFalse(Route::has('receipts.attachments.destroy'));
    }
}
