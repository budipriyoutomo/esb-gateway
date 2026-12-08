<?php

namespace App\Sync\Masters\Types;

use App\Domain\Canonical\SupplierCategoryDraft;
use App\Domain\Canonical\SupplierCategoryQuery;
use App\Domain\Canonical\SupplierCategorySummary;
use App\Integrations\Contracts\SupplierCategorySource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Sync\Masters\SyncableMaster;
use App\Sync\Masters\SyncFieldDifference;
use App\Sync\Masters\SyncMasterListItem;
use App\Sync\Masters\SyncMasterListPage;
use App\Sync\Masters\SyncMasterTargetRecord;
use App\Sync\Masters\SyncMasterType;
use App\Sync\ReferenceResolver;
use App\Sync\SyncResolution;

/**
 * Supplier categories in a master sync (ADR-036, TODO-master-sync.md M4).
 *
 * A category is only a name, so the name is the key: compared without case
 * and with runs of spaces as one. Two names that differ only that way are the
 * same category, and an update makes the target's spelling the source's.
 *
 * The list row holds the whole category, so no detail is read. The target's
 * list is read whole once per instance: its search filter is not documented
 * to match exactly, and categories are few.
 */
final class SupplierCategoryMaster implements SyncableMaster
{
    private const PAGE_SIZE = 100;

    /** A bound on the target read: PAGE_SIZE × this many categories. */
    private const MAX_TARGET_PAGES = 50;

    /** @var array<string, array<string, list<SyncMasterTargetRecord>>> target records by connection, then key */
    private array $targetByKey = [];

    public function type(): SyncMasterType
    {
        return SyncMasterType::SupplierCategory;
    }

    public function listPage(EsbConnectionScope $source, int $page, int $limit): SyncMasterListPage
    {
        $result = $source->make(SupplierCategorySource::class)->listCategories(new SupplierCategoryQuery(page: $page, limit: $limit));

        $items = [];

        foreach ($result->categories as $category) {
            if ($category->id === null) {
                continue;
            }

            $items[] = new SyncMasterListItem($category->id, trim($category->name), $this->payloadOf($category));
        }

        return new SyncMasterListPage(
            $items,
            $result->pagination->count ?? count($items),
            $result->pagination?->hasMorePages() ?? false,
        );
    }

    public function fetch(EsbConnectionScope $source, SyncMasterListItem $item): array
    {
        if ($item->payload !== null) {
            return $item->payload;
        }

        $category = $source->make(SupplierCategorySource::class)->findCategory($item->sourceId);

        return $category === null
            ? ['id' => $item->sourceId, 'name' => $item->label, 'active' => true]
            : ['id' => $category->id, 'name' => $category->name, 'active' => $category->active ?? true];
    }

    public function key(array $payload): string
    {
        return self::normalise((string) ($payload['name'] ?? ''));
    }

    public function label(array $payload): string
    {
        return trim((string) ($payload['name'] ?? ''));
    }

    public function fingerprint(array $payload): array
    {
        return [
            'name' => (string) ($payload['name'] ?? ''),
            'active' => (bool) ($payload['active'] ?? true),
        ];
    }

    public function resolve(array $payload, ReferenceResolver $references): SyncResolution
    {
        $name = $this->label($payload);

        if ($name === '') {
            return SyncResolution::blocked(['The category has no name.']);
        }

        return SyncResolution::ready(['name' => $name]);
    }

    public function findOnTarget(EsbConnectionScope $target, array $payload): array
    {
        return $this->targetIndex($target)[$this->key($payload)] ?? [];
    }

    public function differences(array $draft, SyncMasterTargetRecord $target): array
    {
        $source = (string) ($draft['name'] ?? '');
        $current = (string) ($target->payload['name'] ?? '');

        return $source === $current ? [] : [new SyncFieldDifference('name', 'Name', $current, $source)];
    }

    public function create(EsbConnectionScope $target, array $draft): ?int
    {
        unset($this->targetByKey[$target->name()]);

        return $target->make(SupplierCategorySource::class)->createCategory(new SupplierCategoryDraft((string) $draft['name']));
    }

    public function update(EsbConnectionScope $target, int $targetId, array $draft): void
    {
        unset($this->targetByKey[$target->name()]);

        $target->make(SupplierCategorySource::class)->updateCategory($targetId, new SupplierCategoryDraft((string) $draft['name']));
    }

    /**
     * @return array<string, list<SyncMasterTargetRecord>>
     */
    private function targetIndex(EsbConnectionScope $target): array
    {
        if (isset($this->targetByKey[$target->name()])) {
            return $this->targetByKey[$target->name()];
        }

        $source = $target->make(SupplierCategorySource::class);
        $index = [];
        $page = 1;

        do {
            $result = $source->listCategories(new SupplierCategoryQuery(page: $page, limit: self::PAGE_SIZE));

            foreach ($result->categories as $category) {
                if ($category->id === null) {
                    continue;
                }

                $name = $category->name;
                $notes = $category->active === false
                    ? [sprintf('%s is inactive in %s. The sync does not restore it.', trim($name), $target->name())]
                    : [];

                $index[self::normalise($name)][] = new SyncMasterTargetRecord($category->id, $name, $this->payloadOf($category), $notes);
            }

            $page++;
        } while (($result->pagination?->hasMorePages() ?? false) && $result->categories !== [] && $page <= self::MAX_TARGET_PAGES);

        return $this->targetByKey[$target->name()] = $index;
    }

    /**
     * @return array{id: int|null, name: string, active: bool}
     */
    private function payloadOf(SupplierCategorySummary $category): array
    {
        return ['id' => $category->id, 'name' => $category->name, 'active' => $category->active ?? true];
    }

    private static function normalise(string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($name)));
    }
}
