<?php

namespace App\Sync;

/**
 * The outcome of validating one stored copy against the target: either the
 * draft to send, in the target's ids, or every reason it cannot be sent.
 */
final readonly class SyncResolution
{
    /**
     * @param  array<string, mixed>|null  $draft
     * @param  list<string>  $reasons
     */
    private function __construct(
        public ?array $draft,
        public array $reasons,
    ) {}

    /**
     * @param  array<string, mixed>  $draft
     */
    public static function ready(array $draft): self
    {
        return new self($draft, []);
    }

    /**
     * @param  list<string>  $reasons
     */
    public static function blocked(array $reasons): self
    {
        return new self(null, $reasons);
    }

    public function isReady(): bool
    {
        return $this->draft !== null;
    }

    public function status(): SyncDocumentStatus
    {
        return $this->isReady() ? SyncDocumentStatus::Ready : SyncDocumentStatus::Blocked;
    }
}
