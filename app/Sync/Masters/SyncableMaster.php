<?php

namespace App\Sync\Masters;

use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Sync\ReferenceResolver;
use App\Sync\SyncResolution;

/**
 * How one kind of master data is read, compared and written for a master
 * sync (ADR-036, TODO-master-sync.md).
 *
 * One implementation per SyncMasterType, registered in SyncMasterTypes.
 */
interface SyncableMaster
{
    public function type(): SyncMasterType;

    /**
     * One page of the source's list.
     *
     * @throws EsbException
     */
    public function listPage(EsbConnectionScope $source, int $page, int $limit): SyncMasterListPage;

    /**
     * The whole record, as canonical JSON. Returns the list item's payload
     * when it has one.
     *
     * @return array<string, mixed>
     *
     * @throws EsbException
     */
    public function fetch(EsbConnectionScope $source, SyncMasterListItem $item): array;

    /**
     * The natural key the record is matched on, normalised. Never a source id.
     *
     * @param  array<string, mixed>  $payload
     */
    public function key(array $payload): string;

    /**
     * How the screen names the record.
     *
     * @param  array<string, mixed>  $payload
     */
    public function label(array $payload): string;

    /**
     * The part of a payload that would be sent; the stored hash is over this.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function fingerprint(array $payload): array;

    /**
     * Match the payload's references on the target and build the draft to
     * send, or say every reason it cannot be sent. Reads only.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws EsbException
     */
    public function resolve(array $payload, ReferenceResolver $references): SyncResolution;

    /**
     * The target records with the same key as the payload. Reads only.
     *
     * @param  array<string, mixed>  $payload
     * @return list<SyncMasterTargetRecord>
     *
     * @throws EsbException
     */
    public function findOnTarget(EsbConnectionScope $target, array $payload): array;

    /**
     * The fields an update would change on the target. Empty: nothing would.
     *
     * @param  array<string, mixed>  $draft
     * @return list<SyncFieldDifference>
     */
    public function differences(array $draft, SyncMasterTargetRecord $target): array;

    /**
     * Create the record on the target. A non-idempotent write, made once.
     *
     * @param  array<string, mixed>  $draft
     * @return int|null The new record's id, or null when the target confirmed
     *                  without one.
     *
     * @throws EsbException see mayHaveBeenApplied()
     * @throws EsbConfigurationException nothing was sent
     * @throws SyncMasterNotWritten stopped before writing
     * @throws SyncMasterWriteUnconfirmed written; what the target holds is not certain
     */
    public function create(EsbConnectionScope $target, array $draft): ?int;

    /**
     * Overwrite the target record with the draft. Made once.
     *
     * @param  array<string, mixed>  $draft
     *
     * @throws EsbException see mayHaveBeenApplied()
     * @throws EsbConfigurationException nothing was sent
     * @throws SyncMasterNotWritten stopped before writing
     * @throws SyncMasterWriteUnconfirmed written; what the target holds is not certain
     */
    public function update(EsbConnectionScope $target, int $targetId, array $draft): void;
}
