<?php

namespace App\Actions\Receipts;

use App\Actions\Support\DocumentWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Audit\AuditAction;
use App\Integrations\Contracts\ReceiptSource;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Attach files to a receipt ([ESB-065]), under the receipt's lock. The
 * audit names each file with its size and SHA-256.
 */
class ReceiptAttachments
{
    public function __construct(
        private readonly ReceiptSource $receipts,
        private readonly DocumentWrites $writes,
    ) {}

    /**
     * @param  list<array{contents: string, filename: string}>  $files
     *
     * @throws WriteAlreadyInFlight when another write on this receipt is still running
     * @throws EsbException when the ESB call fails; see mayHaveBeenApplied()
     */
    public function attach(string $number, array $files): void
    {
        $this->writes->transition(
            Receipts::approvable(),
            $this->receipts->provider(),
            $number,
            'attach',
            AuditAction::ReceiptAttachmentsUploaded,
            fn () => $this->receipts->attachFiles($number, $files),
            ['files' => array_map(static fn (array $file): array => [
                'filename' => $file['filename'],
                'bytes' => strlen($file['contents']),
                'sha256' => hash('sha256', $file['contents']),
            ], $files)],
        );
    }
}
