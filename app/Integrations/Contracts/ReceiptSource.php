<?php

namespace App\Integrations\Contracts;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\Receipt;
use App\Domain\Canonical\ReceiptDraft;
use App\Domain\Canonical\ReceiptPage;
use App\Domain\Canonical\ReceiptQuery;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Reads receipts ([ESB-062]), changes their state ([ESB-063]) and creates
 * and replaces them ([ESB-064]); the Cash Received menu is the same list
 * locked to cash.
 */
interface ReceiptSource extends OutboundAdapter
{
    /**
     * @throws EsbException
     */
    public function listReceipts(ReceiptQuery $query): ReceiptPage;

    /**
     * The receipt with this number, or null when the provider answers
     * successfully with none.
     *
     * @throws EsbException a not-found refusal surfaces as EsbNotFoundException
     */
    public function findReceipt(string $number): ?Receipt;

    /**
     * The reason is sent with a rejection only.
     *
     * @throws EsbException
     */
    public function decideReceipt(string $number, ApprovalDecision $decision, ?string $reason = null): void;

    /**
     * @throws EsbException
     */
    public function deleteReceipt(string $number): void;

    /**
     * The new number, or null when the provider does not say it.
     *
     * @throws EsbException
     */
    public function createReceipt(ReceiptDraft $draft): ?string;

    /**
     * @throws EsbException
     */
    public function updateReceipt(string $number, ReceiptDraft $draft): void;

    /**
     * @param  list<array{contents: string, filename: string}>  $files
     *
     * @throws EsbException
     */
    public function attachFiles(string $number, array $files): void;
}
