<?php

namespace App\Actions\Intercash;

use App\Actions\Support\DocumentWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Audit\AuditAction;
use App\Integrations\Contracts\IntercashSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Attach files to an intercash transfer, or remove all of them
 * ([ESB-069]), under the transfer's lock. The audit names each file with
 * its size and SHA-256.
 */
class IntercashAttachments
{
    public function __construct(
        private readonly IntercashSource $transfers,
        private readonly DocumentWrites $writes,
    ) {}

    /**
     * @param  list<array{contents: string, filename: string}>  $files
     *
     * @throws WriteAlreadyInFlight when another write on this transfer is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function attach(string $number, array $files): void
    {
        $this->writes->transition(
            IntercashTransfers::approvable(),
            $this->transfers->provider(),
            $number,
            'attach',
            AuditAction::IntercashAttachmentsUploaded,
            fn () => $this->transfers->attachFiles($number, $files),
            ['files' => array_map(static fn (array $file): array => [
                'filename' => $file['filename'],
                'bytes' => strlen($file['contents']),
                'sha256' => hash('sha256', $file['contents']),
            ], $files)],
        );
    }

    /**
     * @throws WriteAlreadyInFlight when another write on this transfer is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function delete(string $number): void
    {
        $this->writes->transition(
            IntercashTransfers::approvable(),
            $this->transfers->provider(),
            $number,
            'detach',
            AuditAction::IntercashAttachmentsDeleted,
            fn () => $this->transfers->deleteAttachments($number),
        );
    }
}
