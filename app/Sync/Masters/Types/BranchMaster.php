<?php

namespace App\Sync\Masters\Types;

use App\Domain\Canonical\Branch;
use App\Domain\Canonical\BranchQuery;
use App\Domain\Canonical\BranchSummary;
use App\Integrations\Contracts\BranchSource;
use App\Integrations\Contracts\PurchaseRequestSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Sync\Masters\SyncableMaster;
use App\Sync\Masters\SyncMasterListItem;
use App\Sync\Masters\SyncMasterListPage;
use App\Sync\Masters\SyncMasterNotWritten;
use App\Sync\Masters\SyncMasterTargetRecord;
use App\Sync\Masters\SyncMasterType;
use App\Sync\ReferenceResolver;
use App\Sync\SyncResolution;
use App\Sync\UnresolvedReference;

/**
 * Branches in a master sync, compared only (ADR-036, TODO-master-sync.md M4,
 * [ESB-051]; owner, 2026-12-16).
 *
 * The ESB documents no branch create or update, so nothing is ever written:
 * the comparison only says which source branches a transaction sync will not
 * find in the target, and what to do there by hand. Every transaction sync
 * matches a branch by its code among the target's active branches
 * (ReferenceResolver::branch()), so this does too:
 *
 *  - one active target branch with the code: same, whatever its name (another
 *    name is a note);
 *  - none, only an inactive one, or more than one: blocked, saying which.
 *
 * Same and blocked offer no action, so no write is ever offered. GET /branch
 * returns every branch at once without its status; the status is whether the
 * branch is also in the active-only list.
 */
final class BranchMaster implements SyncableMaster
{
    /** GET /branch is not paged by the ESB: the whole list in one read. */
    private const WHOLE_LIST_LIMIT = 100000;

    /** @var array<string, list<array{id: int, code: string|null, name: string, active: bool}>> branches by connection */
    private array $branches = [];

    public function type(): SyncMasterType
    {
        return SyncMasterType::Branch;
    }

    public function listPage(EsbConnectionScope $source, int $page, int $limit): SyncMasterListPage
    {
        $all = $this->branchesOf($source);
        $limit = max(1, $limit);

        $items = array_map(
            static fn (array $branch): SyncMasterListItem => new SyncMasterListItem($branch['id'], $branch['name'], $branch),
            array_slice($all, (max(1, $page) - 1) * $limit, $limit),
        );

        return new SyncMasterListPage($items, count($all), max(1, $page) * $limit < count($all));
    }

    public function fetch(EsbConnectionScope $source, SyncMasterListItem $item): array
    {
        return $item->payload ?? ['id' => $item->sourceId, 'code' => null, 'name' => $item->label, 'active' => true];
    }

    public function key(array $payload): string
    {
        $code = ReferenceResolver::normalise(is_string($payload['code'] ?? null) ? $payload['code'] : null);

        if ($code !== '') {
            return 'code:'.$code;
        }

        // Not a match key: a branch without a code is shown, blocked, so the
        // operator sees why transaction syncs cannot match it.
        return is_int($payload['id'] ?? null) ? 'no-code:'.$payload['id'] : '';
    }

    public function label(array $payload): string
    {
        return trim((string) ($payload['name'] ?? ''));
    }

    public function fingerprint(array $payload): array
    {
        return array_diff_key($payload, ['id' => true]);
    }

    public function resolve(array $payload, ReferenceResolver $references): SyncResolution
    {
        $name = $this->label($payload);
        $code = ReferenceResolver::normalise(is_string($payload['code'] ?? null) ? $payload['code'] : null);

        if ($code === '') {
            return SyncResolution::blocked([sprintf(
                'Branch "%s" has no code in %s, and transaction syncs match branches only by code. Give it a code in %s, then pull again.',
                $name, $references->sourceName(), $references->sourceName(),
            )]);
        }

        try {
            $target = $references->targetBranchByCode($code, $name);
        } catch (UnresolvedReference $exception) {
            return SyncResolution::blocked([$exception->getMessage()]);
        }

        return SyncResolution::ready(['code' => $code, 'name' => $name, 'targetId' => $target->targetId]);
    }

    public function findOnTarget(EsbConnectionScope $target, array $payload): array
    {
        $code = ReferenceResolver::normalise(is_string($payload['code'] ?? null) ? $payload['code'] : null);
        $records = [];

        foreach ($this->branchesOf($target) as $branch) {
            // Only active ones, as transaction syncs see them; resolve()
            // already made sure there is exactly one.
            if (! $branch['active'] || $code === '' || ReferenceResolver::normalise($branch['code']) !== $code) {
                continue;
            }

            $notes = ReferenceResolver::normalise($branch['name']) === ReferenceResolver::normalise($this->label($payload))
                ? []
                : [sprintf(
                    '%s names it "%s". Transaction syncs match branches by code, so this does not stop them. The ESB has no API to rename a branch.',
                    $target->name(), $branch['name'],
                )];

            $records[] = new SyncMasterTargetRecord($branch['id'], $branch['name'], $branch, $notes);
        }

        return $records;
    }

    public function differences(array $draft, SyncMasterTargetRecord $target): array
    {
        // Nothing can be written, so nothing is offered as an update.
        return [];
    }

    public function create(EsbConnectionScope $target, array $draft): ?int
    {
        throw new SyncMasterNotWritten(sprintf('The ESB has no API to create a branch, so nothing was sent. Create it in %s by hand.', $target->name()));
    }

    public function update(EsbConnectionScope $target, int $targetId, array $draft): void
    {
        throw new SyncMasterNotWritten(sprintf('The ESB has no API to change a branch, so nothing was sent. Change it in %s by hand.', $target->name()));
    }

    /**
     * Every branch of a connection, active or not, in the ESB's order.
     *
     * @return list<array{id: int, code: string|null, name: string, active: bool}>
     *
     * @throws EsbException
     */
    private function branchesOf(EsbConnectionScope $connection): array
    {
        if (isset($this->branches[$connection->name()])) {
            return $this->branches[$connection->name()];
        }

        $activeIds = array_map(
            static fn (Branch $branch): int => $branch->id,
            $connection->make(PurchaseRequestSource::class)->listBranches(),
        );

        return $this->branches[$connection->name()] = array_map(
            static fn (BranchSummary $branch): array => [
                'id' => $branch->id,
                'code' => $branch->code === null ? null : trim($branch->code),
                'name' => trim($branch->name),
                'active' => in_array($branch->id, $activeIds, true),
            ],
            $connection->make(BranchSource::class)->listBranches(new BranchQuery(limit: self::WHOLE_LIST_LIMIT))->branches,
        );
    }
}
