<?php

namespace App\Sync\Masters\Types;

use App\Domain\Canonical\DocumentTemplate;
use App\Domain\Canonical\DocumentTemplateDraft;
use App\Domain\Canonical\DocumentTemplateDraftLine;
use App\Domain\Canonical\DocumentTemplateLine;
use App\Domain\Canonical\DocumentTemplateQuery;
use App\Domain\Canonical\DocumentTemplateType;
use App\Integrations\Contracts\DocumentTemplateSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Sync\Masters\CopiesInactiveRecords;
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
 * Document templates in a master sync (ADR-036, TODO-master-sync.md M4,
 * [ESB-016]).
 *
 * A purchase request is matched on the target through its template, by the
 * template's name on the branch (ReferenceResolver::requestTemplate), so a
 * template copied here is what lets a purchase request sync find it.
 *
 * The key is the name, without case and with runs of spaces as one: the ERP
 * refuses a second template with the same name (ADR-023). The source's detail
 * is read for every template.
 *
 * The draft names the target's branches (by code), products (by code and
 * unit), purposes (by name), supplier (by code, or by name when it has
 * none: ADR-038), currency (by sign) and
 * destination branch (by code). The request process (0-3) and mode ("+"/"-")
 * are ids the vendor fixes for every company, so they are copied as they
 * are. Cost centers have no adapter yet: a template with any is blocked
 * (TBD), as a purchase request with one is.
 *
 * An update replaces the target's template (PUT), so it sends back
 * everything only the target has -- branches, products, cost centers, and a
 * supplier, currency, destination or flag the source leaves unset -- and
 * never takes anything away (TODO-master-sync.md 0.2).
 *
 * A template inactive at the source is not blocked (CopiesInactiveRecords;
 * owner, 2026-12-16): it is created inactive. It never deactivates a template
 * the target already has: the target's own status is kept.
 */
final class DocumentTemplateMaster implements CopiesInactiveRecords, SyncableMaster
{
    private const PAGE_SIZE = DocumentTemplateQuery::MAX_LIMIT;

    /** A bound on the target read: PAGE_SIZE × this many templates. */
    private const MAX_TARGET_PAGES = 100;

    /** Draft field => how a difference names it. Branches and lines come after. */
    private const FIELDS = [
        'name' => 'Name',
        'typeId' => 'Type (1 Purchase Request, 2 Usage Management, 3 Item Journal)',
        'active' => 'Active',
        'autoTransfer' => 'Auto transfer',
        'allowZeroPricelist' => 'Allow zero pricelist',
        'supplierId' => 'Supplier (id)',
        'currencyId' => 'Currency (id)',
        'destinationBranchId' => 'Destination branch (id)',
    ];

    /** Optional fields an update keeps from the target when the source leaves them unset. */
    private const KEPT_WHEN_UNSET = ['autoTransfer', 'allowZeroPricelist', 'supplierId', 'currencyId', 'destinationBranchId'];

    /** The fields of a draft line. */
    private const LINE_FIELDS = ['productDetailId', 'productCode', 'uomName', 'productName', 'name', 'purposeId', 'requestProcessId', 'mode', 'active'];

    /** @var array<string, array<string, list<int>>> target template ids by connection, then key */
    private array $targetIds = [];

    /** @var array<string, array<int, DocumentTemplate|null>> target templates by connection, then id */
    private array $targetTemplates = [];

    public function type(): SyncMasterType
    {
        return SyncMasterType::DocumentTemplate;
    }

    public function listPage(EsbConnectionScope $source, int $page, int $limit): SyncMasterListPage
    {
        $result = $source->make(DocumentTemplateSource::class)->listDocumentTemplates(
            new DocumentTemplateQuery(page: $page, limit: min($limit, DocumentTemplateQuery::MAX_LIMIT)),
        );

        $items = [];

        foreach ($result->templates as $template) {
            if ($template->id !== null) {
                $items[] = new SyncMasterListItem($template->id, trim($template->name));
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
        $template = $source->make(DocumentTemplateSource::class)->findDocumentTemplate($item->sourceId);

        return $template === null ? ['id' => $item->sourceId, 'name' => $item->label] : self::payloadOf($template);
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
        $target = $references->targetName();
        $name = $this->label($payload);
        $typeId = $payload['typeId'] ?? null;
        $sourceBranchIds = self::ids($payload['branchIds'] ?? null);
        $lines = self::rows($payload['lines'] ?? null);

        if ($name === '') {
            $reasons[] = 'The template has no name.';
        }

        if (! is_int($typeId) || DocumentTemplateType::tryFrom($typeId) === null) {
            $reasons[] = 'The template has no type the ERP knows (1 Purchase Request, 2 Usage Management, 3 Item Journal).';
        }

        if ($sourceBranchIds === []) {
            $reasons[] = 'The template has no branch; the ERP needs at least one.';
        }

        if ($lines === []) {
            $reasons[] = 'The template has no product; the ERP needs at least one.';
        }

        $branchIds = [];

        foreach ($sourceBranchIds as $sourceBranchId) {
            try {
                $branchIds[] = $references->branch($sourceBranchId)->targetId;
            } catch (UnresolvedReference $exception) {
                $reasons[] = $exception->getMessage();
            }
        }

        if (self::ids($payload['costCenterIds'] ?? null) !== []) {
            $reasons[] = sprintf('Cost centers: matching cost centers in %s is not supported yet.', $target);
        }

        $reference = static function (callable $match) use (&$reasons): ?int {
            try {
                return $match()->targetId;
            } catch (UnresolvedReference $exception) {
                $reasons[] = $exception->getMessage();

                return null;
            }
        };

        $supplierId = self::id($payload['supplierId'] ?? null);
        $currencyId = self::id($payload['currencyId'] ?? null);
        $destinationId = self::id($payload['destinationBranchId'] ?? null);

        $draft = [
            'name' => $name,
            'typeId' => $typeId,
            'active' => ($payload['active'] ?? true) !== false,
            'autoTransfer' => self::flag($payload['autoTransfer'] ?? null),
            'allowZeroPricelist' => self::flag($payload['allowZeroPricelist'] ?? null),
            // A supplier with no code is matched by name (ADR-038).
            'supplierId' => $supplierId === null ? null : $reference(static fn () => $references->supplierByCodeOrName($supplierId)),
            'currencyId' => $currencyId === null ? null : $reference(static fn () => $references->currency($currencyId)),
            'destinationBranchId' => $destinationId === null ? null : $reference(static fn () => $references->branch($destinationId)),
            'branchIds' => array_values(array_unique($branchIds)),
            'costCenterIds' => [],
        ];

        [$draft['lines'], $lineReasons] = $this->resolveLines($lines, $references, $target);
        array_push($reasons, ...$lineReasons);

        return $reasons === [] ? SyncResolution::ready($draft) : SyncResolution::blocked(array_values(array_unique($reasons)));
    }

    public function findOnTarget(EsbConnectionScope $target, array $payload): array
    {
        $records = [];

        foreach ($this->targetIndex($target)[$this->key($payload)] ?? [] as $id) {
            $template = $this->targetTemplate($target, $id);

            if ($template === null) {
                continue;
            }

            $notes = $template->active === false
                ? [sprintf('%s is inactive in %s. The sync does not restore it.', trim($template->name), $target->name())]
                : [];

            $records[] = new SyncMasterTargetRecord($template->id, $template->name, self::payloadOf($template), $notes);
        }

        return $records;
    }

    public function differences(array $draft, SyncMasterTargetRecord $target): array
    {
        $merged = self::merged($draft, $target->payload);
        $differences = [];

        foreach (self::FIELDS as $field => $label) {
            $source = self::text($merged[$field] ?? null);
            $current = self::text($target->payload[$field] ?? null);

            if ($source !== $current) {
                $differences[] = new SyncFieldDifference($field, $label, $current, $source);
            }
        }

        $source = self::idsText($merged['branchIds'] ?? null);
        $current = self::idsText($target->payload['branchIds'] ?? null);

        if ($source !== $current) {
            $differences[] = new SyncFieldDifference('branchIds', 'Branches (ids)', $current, $source);
        }

        $source = self::linesText(self::rows($merged['lines'] ?? null));
        $current = self::linesText(self::rows($target->payload['lines'] ?? null));

        if ($source !== $current) {
            $differences[] = new SyncFieldDifference('lines', 'Products', $current, $source);
        }

        return $differences;
    }

    public function create(EsbConnectionScope $target, array $draft): ?int
    {
        unset($this->targetIds[$target->name()]);

        $id = $target->make(DocumentTemplateSource::class)->createDocumentTemplate(self::draftOf($draft));

        if ($id !== null) {
            return $id;
        }

        // The vendor's create result names no id (TBD): find it by name.
        unset($this->targetIds[$target->name()]);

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
        try {
            $current = $this->targetTemplate($target, $targetId);
        } catch (EsbException $exception) {
            throw new SyncMasterNotWritten(sprintf('%s could not be read before the update, so nothing was sent: %s', $target->name(), $exception->safeMessage()));
        }

        if ($current === null) {
            throw new SyncMasterNotWritten(sprintf('%s no longer has document template %d, so nothing was sent.', $target->name(), $targetId));
        }

        $merged = self::merged($draft, self::payloadOf($current));

        unset($this->targetIds[$target->name()], $this->targetTemplates[$target->name()][$targetId]);

        $target->make(DocumentTemplateSource::class)->updateDocumentTemplate($targetId, self::draftOf($merged));
    }

    /**
     * Each source line on the target: the product by its code and unit, the
     * purpose by its name. The code comes from the line, or else from the
     * source's product.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function resolveLines(array $lines, ReferenceResolver $references, string $target): array
    {
        $draftLines = [];
        $reasons = [];
        $seen = [];

        foreach ($lines as $index => $line) {
            $number = $index + 1;
            $productName = trim((string) ($line['productName'] ?? ''));
            $code = trim((string) ($line['productCode'] ?? ''));
            $unit = trim((string) ($line['uomName'] ?? ''));
            $sourceDetailId = self::id($line['productDetailId'] ?? null);
            $productId = self::id($line['productId'] ?? null);
            $failed = false;

            if ($code === '' && $sourceDetailId !== null && $productId !== null) {
                try {
                    $code = $references->sourceProductCode($sourceDetailId, $productId, null, $productName);
                } catch (UnresolvedReference $exception) {
                    $reasons[] = sprintf('Line %d, %s: %s', $number, $productName, $exception->getMessage());

                    continue;
                }
            }

            $described = sprintf('Line %d, %s', $number, $code === '' ? $productName : $code).($unit === '' ? '' : ' ('.$unit.')');

            if ($code === '' || $unit === '') {
                $reasons[] = sprintf('%s: it has no product code or unit, so it cannot be matched in %s.', $described, $target);

                continue;
            }

            $productDetailId = null;

            try {
                $productDetailId = $references->productDetail($code, $unit)->targetId;
            } catch (UnresolvedReference $exception) {
                $reasons[] = $described.': '.$exception->getMessage();
                $failed = true;
            }

            $purposeId = self::id($line['purposeId'] ?? null);

            if ($purposeId !== null) {
                try {
                    $purposeId = $references->purpose($purposeId)->targetId;
                } catch (UnresolvedReference $exception) {
                    $reasons[] = $described.': '.$exception->getMessage();
                    $failed = true;
                }
            }

            if ($failed || $productDetailId === null) {
                continue;
            }

            if (isset($seen[$productDetailId])) {
                $reasons[] = sprintf('%s: matches the same product in %s as line %d.', $described, $target, $seen[$productDetailId]);

                continue;
            }

            $seen[$productDetailId] = $number;

            $draftLines[] = [
                'productDetailId' => $productDetailId,
                'productCode' => $code,
                'uomName' => $unit,
                'productName' => $productName,
                'name' => $line['name'] ?? null,
                'purposeId' => $purposeId,
                'requestProcessId' => $line['requestProcessId'] ?? null,
                'mode' => $line['mode'] ?? null,
                'active' => ($line['active'] ?? true) !== false,
            ];
        }

        return [$draftLines, $reasons];
    }

    /**
     * The draft as an update would send it over the target's template: the
     * source's fields, the target's where the source leaves one unset; the
     * source's branches and lines, then those only the target has; the
     * target's cost centers.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    private static function merged(array $draft, array $target): array
    {
        // An inactive source template never deactivates the target's.
        if (($draft['active'] ?? true) === false && array_key_exists('active', $target)) {
            $draft['active'] = $target['active'];
        }

        foreach (self::KEPT_WHEN_UNSET as $field) {
            $draft[$field] ??= $target[$field] ?? null;
        }

        $branchIds = self::ids($draft['branchIds'] ?? null);
        $draft['branchIds'] = [...$branchIds, ...array_values(array_diff(self::ids($target['branchIds'] ?? null), $branchIds))];
        $draft['costCenterIds'] = self::ids($target['costCenterIds'] ?? null);

        $lines = self::rows($draft['lines'] ?? null);
        $sourceDetailIds = array_column($lines, 'productDetailId');

        foreach (self::rows($target['lines'] ?? null) as $line) {
            if (! in_array($line['productDetailId'] ?? null, $sourceDetailIds, true)) {
                $lines[] = array_intersect_key($line, array_flip(self::LINE_FIELDS));
            }
        }

        $draft['lines'] = $lines;

        return $draft;
    }

    /**
     * @return array<string, list<int>> template ids by key
     *
     * @throws EsbException
     */
    private function targetIndex(EsbConnectionScope $target): array
    {
        if (isset($this->targetIds[$target->name()])) {
            return $this->targetIds[$target->name()];
        }

        $templates = $target->make(DocumentTemplateSource::class);
        $index = [];
        $page = 1;

        do {
            $result = $templates->listDocumentTemplates(new DocumentTemplateQuery(page: $page, limit: self::PAGE_SIZE));

            foreach ($result->templates as $template) {
                $key = $this->key(['name' => $template->name]);

                if ($template->id !== null && $key !== '') {
                    $index[$key][] = $template->id;
                }
            }

            $page++;
        } while (($result->pagination?->hasMorePages() ?? false) && $result->templates !== [] && $page <= self::MAX_TARGET_PAGES);

        return $this->targetIds[$target->name()] = $index;
    }

    /**
     * @throws EsbException
     */
    private function targetTemplate(EsbConnectionScope $target, int $id): ?DocumentTemplate
    {
        if (! array_key_exists($id, $this->targetTemplates[$target->name()] ?? [])) {
            $this->targetTemplates[$target->name()][$id] = $target->make(DocumentTemplateSource::class)->findDocumentTemplate($id);
        }

        return $this->targetTemplates[$target->name()][$id];
    }

    /**
     * What is stored and compared: no line ids, stock or cost, which move on
     * their own.
     *
     * @return array<string, mixed>
     */
    private static function payloadOf(DocumentTemplate $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'typeId' => $template->type?->value,
            'active' => $template->active ?? true,
            'autoTransfer' => $template->autoTransfer,
            'allowZeroPricelist' => $template->allowZeroPricelist,
            'supplierId' => $template->supplierId,
            'currencyId' => $template->currencyId,
            'destinationBranchId' => $template->destinationBranchId,
            'branchIds' => $template->branchIds,
            'costCenterIds' => $template->costCenterIds,
            'lines' => array_map(static fn (DocumentTemplateLine $line): array => [
                'productDetailId' => $line->productDetailId,
                'productId' => $line->productId,
                'productCode' => $line->productCode,
                'uomName' => $line->uomName,
                'productName' => $line->productName,
                'name' => $line->name,
                'purposeId' => $line->purposeId,
                'requestProcessId' => $line->requestProcessId,
                'mode' => $line->mode,
                'active' => $line->active ?? true,
            ], $template->lines),
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     */
    private static function draftOf(array $draft): DocumentTemplateDraft
    {
        return new DocumentTemplateDraft(
            name: (string) ($draft['name'] ?? ''),
            type: DocumentTemplateType::from((int) ($draft['typeId'] ?? 0)),
            active: ($draft['active'] ?? true) !== false,
            branchIds: self::ids($draft['branchIds'] ?? null),
            lines: array_map(static fn (array $line): DocumentTemplateDraftLine => new DocumentTemplateDraftLine(
                productDetailId: (int) ($line['productDetailId'] ?? 0),
                // The ERP's own templates may have lines without a name.
                name: is_string($line['name'] ?? null) ? $line['name'] : '',
                purposeId: self::id($line['purposeId'] ?? null),
                requestProcessId: is_int($line['requestProcessId'] ?? null) ? $line['requestProcessId'] : null,
                mode: is_string($line['mode'] ?? null) && $line['mode'] !== '' ? $line['mode'] : null,
                active: ($line['active'] ?? true) !== false,
            ), self::rows($draft['lines'] ?? null)),
            autoTransfer: self::flag($draft['autoTransfer'] ?? null),
            allowZeroPricelist: self::flag($draft['allowZeroPricelist'] ?? null),
            supplierId: self::id($draft['supplierId'] ?? null),
            currencyId: self::id($draft['currencyId'] ?? null),
            destinationBranchId: self::id($draft['destinationBranchId'] ?? null),
            costCenterIds: self::ids($draft['costCenterIds'] ?? null),
        );
    }

    /**
     * Lines as one entry each, sorted: what is compared.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private static function linesText(array $lines): string
    {
        $texts = array_map(static function (array $line): string {
            $parts = [
                trim(sprintf(
                    '%s %s #%s',
                    mb_strtoupper(trim((string) ($line['productCode'] ?? ''))),
                    mb_strtoupper(trim((string) ($line['uomName'] ?? ''))),
                    (string) ($line['productDetailId'] ?? '?'),
                )),
                trim((string) ($line['name'] ?? '')),
                isset($line['purposeId']) ? 'purpose #'.$line['purposeId'] : null,
                isset($line['requestProcessId']) ? 'process '.$line['requestProcessId'] : null,
                isset($line['mode']) && $line['mode'] !== '' ? 'mode '.$line['mode'] : null,
                ($line['active'] ?? true) === false ? 'inactive' : null,
            ];

            return implode(' · ', array_filter($parts, static fn (?string $part): bool => $part !== null && $part !== ''));
        }, $lines);

        sort($texts);

        return implode('; ', $texts);
    }

    private static function idsText(mixed $ids): string
    {
        $ids = self::ids($ids);
        sort($ids);

        return implode(', ', $ids);
    }

    /**
     * A value as a difference shows it: '' for none, Yes/No for flags.
     */
    private static function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function flag(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    private static function id(mixed $value): ?int
    {
        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * @return list<int>
     */
    private static function ids(mixed $ids): array
    {
        return is_array($ids) ? array_values(array_filter($ids, static fn (mixed $id): bool => is_int($id) && $id > 0)) : [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    private static function normalisedName(mixed $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', trim((string) $name)));
    }
}
