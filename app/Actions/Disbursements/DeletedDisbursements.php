<?php

namespace App\Actions\Disbursements;

/**
 * What became of each number in a bulk delete (DeleteDisbursements).
 */
final class DeletedDisbursements
{
    /** @var list<string> Confirmed deleted by the ERP. */
    public array $deleted = [];

    /** @var list<string> Skipped: another write on it was still running. */
    public array $inFlight = [];

    /** @var array<string, string> Number => correlation id; may or may not be gone. */
    public array $unconfirmed = [];

    /** @var array<string, string> Number => a message fit for the user; definitely not deleted. */
    public array $failed = [];

    public function total(): int
    {
        return count($this->deleted) + count($this->inFlight) + count($this->unconfirmed) + count($this->failed);
    }

    public function allDeleted(): bool
    {
        return count($this->deleted) === $this->total();
    }
}
