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
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Fixtures\CoreIntercash;

/**
 * Intercash attachments ([ESB-069], S4): PATCH .../attachment with the files
 * under one field, DELETE .../attachment to remove every one of them;
 * esb.invoke + intercash.manage, one attempt, the transfer's lock, audited.
 * The upload keeps only the "existing" file ids it is sent, which the detail
 * does not give: files are attached only while there are none.
 */
class IntercashAttachmentTest extends FinanceTestCase
{
    private const ATTACHMENT_URL = 'https://stg7.esb.co.id/core-int/intercash/'.CoreIntercash::NUMBER.'/attachment';

    private function manager(): User
    {
        return $this->userWithRole(Role::IntegrationOperator, 'intercash.manage');
    }

    private function jpg(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('slip setor.jpg', "\xFF\xD8\xFF\xE0 rest");
    }

    /**
     * @param  list<UploadedFile>|null  $files
     */
    private function upload(?array $files = null, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())
            ->post(route('intercash.attachments.store', CoreIntercash::NUMBER), ['files' => $files ?? [$this->jpg()]]);
    }

    private function remove(?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager())
            ->delete(route('intercash.attachments.destroy', CoreIntercash::NUMBER));
    }

    /**
     * @param  list<string>  $sent  "METHOD URL" of every request.
     */
    private function fakeUpstream(array &$sent, int $attachments = 0): void
    {
        Http::fake(function (Request $request) use (&$sent, $attachments) {
            $sent[] = $request->method().' '.$request->url();

            return $request->method() === 'GET'
                ? Http::response(CoreIntercash::detail(['imageUrls' => array_map(
                    static fn (int $i): string => 'https://cdn.example.test/'.$i.'.jpg',
                    $attachments === 0 ? [] : range(1, $attachments),
                )]))
                : Http::response(CoreIntercash::write(result: ['urls' => []]));
        });
    }

    #[Test]
    public function attachments_need_esb_invoke_and_the_manage_permission(): void
    {
        Http::fake();

        foreach ([$this->userWithRole(Role::IntegrationOperator, 'intercash.approve'), $this->userWithRole(Role::Viewer, 'intercash.manage')] as $user) {
            $this->upload(user: $user)->assertForbidden();
            $this->remove($user)->assertForbidden();
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function files_are_sent_once_under_one_field_and_audited(): void
    {
        $sent = [];
        $this->fakeUpstream($sent);
        $manager = $this->manager();

        $this->upload(user: $manager)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('intercash.show', CoreIntercash::NUMBER))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $this->assertSame(['PATCH '.self::ATTACHMENT_URL], array_values(array_filter($sent, static fn (string $line): bool => ! str_starts_with($line, 'GET '))));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->hasFile('files', "\xFF\xD8\xFF\xE0 rest", 'slip setor.jpg'));

        $audit = AuditLog::query()->sole();
        $this->assertSame('intercash.attachments-uploaded', $audit->action);
        $this->assertSame($manager->id, $audit->actor_id);
        $this->assertSame(['slip setor.jpg'], array_column($audit->metadata['files'], 'filename'));
    }

    #[Test]
    public function an_upload_that_would_drop_the_current_attachments_is_not_sent(): void
    {
        $sent = [];
        $this->fakeUpstream($sent, attachments: 1);

        $this->upload()
            ->assertRedirect(route('intercash.show', CoreIntercash::NUMBER))
            ->assertSessionHas('inertia.flash_data.toast.type', 'warning');

        $this->assertNotContains('PATCH '.self::ATTACHMENT_URL, $sent);
        $this->assertSame(0, AuditLog::query()->count());
    }

    #[Test]
    public function a_file_of_another_type_or_too_many_never_reach_the_esb(): void
    {
        Http::fake();

        $this->upload([UploadedFile::fake()->createWithContent('nota.docx', "PK\x03\x04 rest")])->assertSessionHasErrors('files.0');
        $this->upload([UploadedFile::fake()->create('big.jpg', 2049, 'image/jpeg')])->assertSessionHasErrors('files.0');
        $this->upload(array_map(fn (): UploadedFile => $this->jpg(), range(1, 6)))->assertSessionHasErrors('files');

        Http::assertNothingSent();
    }

    #[Test]
    public function a_manager_can_remove_every_attachment(): void
    {
        $sent = [];
        $this->fakeUpstream($sent, attachments: 2);
        $manager = $this->manager();

        $this->remove($manager)
            ->assertRedirect(route('intercash.show', CoreIntercash::NUMBER))
            ->assertSessionHas('inertia.flash_data.toast.type', 'success');

        $this->assertSame(['DELETE '.self::ATTACHMENT_URL], $sent);

        $audit = AuditLog::query()->sole();
        $this->assertSame('intercash.attachments-deleted', $audit->action);
        $this->assertSame($manager->id, $audit->actor_id);
        $this->assertSame(CoreIntercash::NUMBER, $audit->metadata['number']);
    }

    #[Test]
    public function an_unconfirmed_removal_is_audited_once(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts): never {
            $attempts++;

            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->remove()->assertSessionHas('inertia.flash_data.unconfirmedWrite.reference');

        $this->assertSame(1, $attempts);

        $audit = AuditLog::query()->sole();
        $this->assertSame('intercash.write-unconfirmed', $audit->action);
        $this->assertSame('detach', $audit->metadata['operation']);
    }

    #[Test]
    public function attaching_and_removing_share_the_transfers_write_lock(): void
    {
        Http::fake();

        $lock = Cache::lock('intercash-write:'.CoreIntercash::NUMBER, 60);
        $lock->get();

        try {
            $this->remove()->assertSessionHas('inertia.flash_data.toast.type', 'warning');
        } finally {
            $lock->release();
        }

        Http::assertNothingSent();
    }
}
