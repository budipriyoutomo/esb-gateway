<?php

namespace App\Sync\Masters\Types;

use App\Domain\Canonical\UnitOfMeasureDraft;
use App\Domain\Canonical\UnitOfMeasureQuery;
use App\Domain\Canonical\UnitOfMeasureSummary;
use App\Integrations\Contracts\UnitOfMeasureSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Sync\Masters\SyncableMaster;
use App\Sync\Masters\SyncFieldDifference;
use App\Sync\Masters\SyncMasterListItem;
use App\Sync\Masters\SyncMasterListPage;
use App\Sync\Masters\SyncMasterNotWritten;
use App\Sync\Masters\SyncMasterTargetRecord;
use App\Sync\Masters\SyncMasterType;
use App\Sync\ReferenceResolver;
use App\Sync\SyncResolution;
use App\Sync\UnresolvedReference;

/**
 * Units of measure in a master sync (ADR-036, TODO-master-sync.md M4,
 * [ESB-020], [ESB-030]; owner, 2026-12-16).
 *
 * A product's units name these units, and every sync matches a product line
 * by product code and unit name, so a unit missing in the target is why a
 * line does not match.
 *
 * The key is the name, without case and with runs of spaces as one: the ERP
 * keeps unit names unique. "PACK @ 10 PC" and "PACK @ 10 PCS" are two units,
 * never one spelt two ways. The list row holds the whole unit except the
 * reference tax id, so the source's detail is not read.
 *
 * The metric is matched by its name; the reference tax code -- the tax
 * authority's unit code (/common/reftax), not a tax rate -- by its code. An
 * update keeps the target's reference tax code when the source has none: a
 * PUT without refTaxID may clear it (open-questions 2.3), and the sync never
 * takes data away.
 */
final class UnitOfMeasureMaster implements SyncableMaster
{
    private const PAGE_SIZE = 100;

    /** A bound on the target read: PAGE_SIZE × this many units. */
    private const MAX_TARGET_PAGES = 100;

    /** Draft field => how a difference names it. */
    private const FIELDS = [
        'name' => 'Name',
        'metricId' => 'Metric (id)',
        'taxCode' => 'Reference tax code',
        'notes' => 'Notes',
    ];

    /** @var array<string, array<string, list<SyncMasterTargetRecord>>> target records by connection, then key */
    private array $targetByKey = [];

    public function type(): SyncMasterType
    {
        return SyncMasterType::UnitOfMeasure;
    }

    public function listPage(EsbConnectionScope $source, int $page, int $limit): SyncMasterListPage
    {
        $result = $source->make(UnitOfMeasureSource::class)->listUnits(new UnitOfMeasureQuery(page: $page, limit: min($limit, self::PAGE_SIZE)));

        $items = [];

        foreach ($result->units as $unit) {
            if ($unit->id !== null) {
                $items[] = new SyncMasterListItem($unit->id, trim($unit->name), self::payloadOf($unit));
            }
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

        $unit = $source->make(UnitOfMeasureSource::class)->findUnit($item->sourceId);

        return $unit === null
            ? ['id' => $item->sourceId, 'name' => $item->label]
            : [
                'id' => $unit->id,
                'name' => $unit->name,
                'metricId' => $unit->metricId,
                'metricName' => $unit->metricName,
                'taxCode' => null,
                'taxName' => null,
                'notes' => $unit->notes,
                'active' => $unit->active ?? true,
            ];
    }

    public function key(array $payload): string
    {
        $name = self::normalisedName($payload['name'] ?? null);

        return $name === '' ? '' : 'name:'.$name;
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
        $reasons = [];
        $name = $this->label($payload);
        $metricId = is_int($payload['metricId'] ?? null) && $payload['metricId'] > 0 ? $payload['metricId'] : null;
        $metricName = self::stringOrNull($payload['metricName'] ?? null);
        $taxCode = self::stringOrNull($payload['taxCode'] ?? null);
        $draft = [
            'name' => $name,
            'metricId' => null,
            'metricName' => $metricName,
            'taxId' => null,
            'taxCode' => $taxCode,
            'notes' => self::stringOrNull($payload['notes'] ?? null),
        ];

        if ($name === '') {
            $reasons[] = 'The unit has no name.';
        }

        if ($metricId === null) {
            $reasons[] = 'The unit has no metric; the ERP needs one.';
        } else {
            try {
                $draft['metricId'] = $references->metric($metricId, $metricName)->targetId;
            } catch (UnresolvedReference $exception) {
                $reasons[] = $exception->getMessage();
            }
        }

        if ($taxCode !== null) {
            try {
                $draft['taxId'] = $references->referenceTaxCode($taxCode, self::stringOrNull($payload['taxName'] ?? null))->targetId;
            } catch (UnresolvedReference $exception) {
                $reasons[] = $exception->getMessage();
            }
        }

        return $reasons === [] ? SyncResolution::ready($draft) : SyncResolution::blocked($reasons);
    }

    public function findOnTarget(EsbConnectionScope $target, array $payload): array
    {
        return $this->targetIndex($target)[$this->key($payload)] ?? [];
    }

    public function differences(array $draft, SyncMasterTargetRecord $target): array
    {
        // A unit the source gives no reference tax code keeps the target's.
        $draft['taxCode'] ??= $target->payload['taxCode'] ?? null;
        $differences = [];

        foreach (self::FIELDS as $field => $label) {
            $source = self::text($draft[$field] ?? null, $field === 'taxCode');
            $current = self::text($target->payload[$field] ?? null, $field === 'taxCode');

            if ($source !== $current) {
                $differences[] = new SyncFieldDifference($field, $label, trim((string) ($target->payload[$field] ?? '')), trim((string) ($draft[$field] ?? '')));
            }
        }

        return $differences;
    }

    public function create(EsbConnectionScope $target, array $draft): ?int
    {
        unset($this->targetByKey[$target->name()]);

        // The ERP's create returns no id: find it by name afterwards.
        $target->make(UnitOfMeasureSource::class)->createUnit(self::draftOf($draft, null));

        unset($this->targetByKey[$target->name()]);

        try {
            $matches = $this->findOnTarget($target, $draft);
        } catch (EsbException) {
            // The create was confirmed; only finding its id failed.
            return null;
        }

        return count($matches) === 1 ? $matches[0]->id : null;
    }

    public function update(EsbConnectionScope $target, int $targetId, array $draft): void
    {
        $units = $target->make(UnitOfMeasureSource::class);

        try {
            $current = $units->findUnit($targetId);
        } catch (EsbException $exception) {
            throw new SyncMasterNotWritten(sprintf('%s could not be read before the update, so nothing was sent: %s', $target->name(), $exception->safeMessage()));
        }

        if ($current === null) {
            throw new SyncMasterNotWritten(sprintf('%s no longer has unit %d, so nothing was sent.', $target->name(), $targetId));
        }

        unset($this->targetByKey[$target->name()]);

        $units->updateUnit($targetId, self::draftOf($draft, $current->taxId));
    }

    /**
     * @return array<string, list<SyncMasterTargetRecord>>
     *
     * @throws EsbException
     */
    private function targetIndex(EsbConnectionScope $target): array
    {
        if (isset($this->targetByKey[$target->name()])) {
            return $this->targetByKey[$target->name()];
        }

        $units = $target->make(UnitOfMeasureSource::class);
        $index = [];
        $page = 1;

        do {
            $result = $units->listUnits(new UnitOfMeasureQuery(page: $page, limit: self::PAGE_SIZE));

            foreach ($result->units as $unit) {
                $key = $this->key(['name' => $unit->name]);

                if ($unit->id === null || $key === '') {
                    continue;
                }

                $notes = $unit->active === false
                    ? [sprintf('%s is inactive in %s. The sync does not restore it.', trim($unit->name), $target->name())]
                    : [];

                $index[$key][] = new SyncMasterTargetRecord($unit->id, $unit->name, self::payloadOf($unit), $notes);
            }

            $page++;
        } while (($result->pagination?->hasMorePages() ?? false) && $result->units !== [] && $page <= self::MAX_TARGET_PAGES);

        return $this->targetByKey[$target->name()] = $index;
    }

    /**
     * @return array<string, mixed>
     */
    private static function payloadOf(UnitOfMeasureSummary $unit): array
    {
        return [
            'id' => $unit->id,
            'name' => $unit->name,
            'metricId' => $unit->metricId,
            'metricName' => $unit->metricName,
            'taxCode' => $unit->taxCode,
            'taxName' => $unit->taxName,
            'notes' => $unit->notes,
            'active' => $unit->active ?? true,
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @param  int|null  $targetTaxId  the target's own, kept when the draft has none
     */
    private static function draftOf(array $draft, ?int $targetTaxId): UnitOfMeasureDraft
    {
        $taxId = is_int($draft['taxId'] ?? null) && $draft['taxId'] > 0 ? $draft['taxId'] : $targetTaxId;

        return new UnitOfMeasureDraft(
            name: (string) ($draft['name'] ?? ''),
            metricId: (int) ($draft['metricId'] ?? 0),
            taxId: $taxId,
            notes: self::stringOrNull($draft['notes'] ?? null),
        );
    }

    /**
     * A value as it is compared: '' for none; a code without case.
     */
    private static function text(mixed $value, bool $code): string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $code ? mb_strtoupper($text) : $text;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function normalisedName(mixed $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $name)));
    }
}
