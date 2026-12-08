<?php

namespace App\Sync;

use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\SyncDocument;

/**
 * How one kind of transaction is read for a sync (TODO-sync-transaksi.md).
 *
 * One implementation per SyncDocumentType, registered in SyncDocumentTypes.
 * Reading since Phase 2, validating since Phase 3, sending since Phase 4.
 */
interface SyncableDocument
{
    public function type(): SyncDocumentType;

    /**
     * One page of the source's list for the filter.
     *
     * @throws EsbException
     */
    public function listPage(EsbConnectionScope $source, SyncPullFilter $filter, int $page, int $limit): SyncListPage;

    /**
     * The full document, as the canonical DTO's JSON.
     *
     * @return array<string, mixed>
     *
     * @throws EsbException
     */
    public function fetch(EsbConnectionScope $source, string $number): array;

    /**
     * The part of a payload that would be sent to the target.
     *
     * The hash is taken over this, not the whole payload: figures the source
     * recalculates every day (stock, suggestions) and documents raised from
     * this one afterwards are not sent, so a change in them must not make a
     * stored copy look stale.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function fingerprint(array $payload): array;

    /**
     * Match a stored payload's references on the target and build the draft
     * to send, or say every reason it cannot be sent.
     *
     * Reads only. A reference without a single match on the target blocks
     * the document: nothing is sent with a guessed id.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws EsbException
     */
    public function resolve(array $payload, string $sourceNumber, ReferenceResolver $references): SyncResolution;

    /**
     * Create the document on the target from a draft resolve() built.
     *
     * A non-idempotent write, made exactly once. The caller holds the copy in
     * `sending` and settles every outcome.
     *
     * @param  array<string, mixed>  $draft
     * @return string|null The target's document number, or null when the
     *                     target confirmed without a usable one.
     *
     * @throws EsbException see mayHaveBeenApplied()
     * @throws EsbConfigurationException when the target is not configured;
     *                                   nothing was sent
     */
    public function create(EsbConnectionScope $target, array $draft): ?string;

    /**
     * Authorize a document the gateway created on the target.
     *
     * @throws EsbException see mayHaveBeenApplied()
     * @throws EsbConfigurationException when the target is not configured;
     *                                   nothing was sent
     */
    public function authorize(EsbConnectionScope $target, string $number): void;

    /**
     * B4 "follow the source status": whether the source has authorized the
     * document, so the target's copy is authorized too. Read from the stored
     * source status, which every pull refreshes.
     */
    public function isAuthorizedAtSource(SyncDocument $document): bool;
}
