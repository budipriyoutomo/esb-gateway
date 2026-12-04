<?php

namespace App\Integrations\Contracts;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\Intercash;
use App\Domain\Canonical\IntercashDraft;
use App\Domain\Canonical\IntercashPage;
use App\Domain\Canonical\IntercashQuery;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Reads transfers between the company's own cash / bank accounts
 * ([ESB-066]), changes their state ([ESB-067]) and creates and replaces them
 * ([ESB-068]).
 */
interface IntercashSource extends OutboundAdapter
{
    /**
     * @throws EsbException
     */
    public function listTransfers(IntercashQuery $query): IntercashPage;

    /**
     * The transfer with this number, or null when the provider answers
     * successfully with none.
     *
     * @throws EsbException a not-found refusal surfaces as EsbNotFoundException
     */
    public function findTransfer(string $number): ?Intercash;

    /**
     * @throws EsbException
     */
    public function decideTransfer(string $number, ApprovalDecision $decision): void;

    /**
     * @throws EsbException
     */
    public function deleteTransfer(string $number): void;

    /**
     * The new number, or null when the provider does not say it.
     *
     * @throws EsbException
     */
    public function createTransfer(IntercashDraft $draft): ?string;

    /**
     * @throws EsbException
     */
    public function updateTransfer(string $number, IntercashDraft $draft): void;

    /**
     * @param  list<array{contents: string, filename: string}>  $files
     *
     * @throws EsbException
     */
    public function attachFiles(string $number, array $files): void;

    /**
     * Removes every attachment: the vendor cannot remove just one.
     *
     * @throws EsbException
     */
    public function deleteAttachments(string $number): void;
}
