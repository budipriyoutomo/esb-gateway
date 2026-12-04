<?php

namespace App\Integrations\Contracts;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\SimpleManufacturing;
use App\Domain\Canonical\SimpleManufacturingDraft;
use App\Domain\Canonical\SimpleManufacturingPage;
use App\Domain\Canonical\SimpleManufacturingQuery;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * Reads simple manufacturing entries ([ESB-054]), changes their state
 * ([ESB-055]) and creates and replaces them ([ESB-056]).
 */
interface SimpleManufacturingSource extends OutboundAdapter
{
    /**
     * @throws EsbException
     */
    public function listEntries(SimpleManufacturingQuery $query): SimpleManufacturingPage;

    /**
     * The entry with this number and its stock check, or null when the
     * provider answers successfully with none. A failed stock check leaves
     * `stockUsed` null.
     *
     * @throws EsbException a not-found refusal surfaces as EsbNotFoundException
     */
    public function findEntry(string $number): ?SimpleManufacturing;

    /**
     * @throws EsbException
     */
    public function decideEntry(string $number, ApprovalDecision $decision): void;

    /**
     * @throws EsbException
     */
    public function deleteEntry(string $number): void;

    /**
     * The new number, or null when the provider does not say it.
     *
     * @throws EsbException
     */
    public function createEntry(SimpleManufacturingDraft $draft): ?string;

    /**
     * @throws EsbException
     */
    public function updateEntry(string $number, SimpleManufacturingDraft $draft): void;
}
