<?php

namespace App\Sync\Types;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\PurchaseRequestDraft;
use App\Domain\Canonical\PurchaseRequestDraftLine;
use App\Domain\Canonical\PurchaseRequestQuery;
use App\Domain\Canonical\PurchaseRequestSummary;
use App\Domain\Canonical\PurchaseRequestTemplateLine;
use App\Integrations\Contracts\PurchaseRequestSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Models\SyncDocument;
use App\Sync\ReferenceResolver;
use App\Sync\ResolvedReference;
use App\Sync\SyncableDocument;
use App\Sync\SyncDocumentType;
use App\Sync\SyncListItem;
use App\Sync\SyncListPage;
use App\Sync\SyncPullFilter;
use App\Sync\SyncResolution;
use App\Sync\UnresolvedReference;

/**
 * Purchase requests, the first transaction the sync carries (B2 default,
 * TODO-sync-transaksi.md Phase 2).
 */
final class PurchaseRequestSync implements SyncableDocument
{
    /**
     * Header fields a create on the target would carry
     * (PurchaseRequestDraft): what the request is for, not who touched it
     * when, nor its status.
     */
    private const HEADER_FIELDS = [
        'number', 'date', 'requiredDate', 'branchId', 'costCenterId', 'projectId',
        'templateId', 'isTemplate', 'notes',
    ];

    /**
     * Line fields a create would carry (PurchaseRequestDraftLine). Stock,
     * suggestions, min/max and the request process are the source's own
     * running figures.
     */
    private const LINE_FIELDS = ['productId', 'productDetailId', 'productCode', 'uomName', 'qty', 'notes'];

    /**
     * The gateway's own ceiling on a purchase request's notes
     * (SavePurchaseRequestRequest). The vendor documents none.
     */
    private const NOTES_MAX = 1000;

    /**
     * Source status names that mean "authorized" (B4). The vendor does not
     * document what each purchase request status id means
     * (docs/esb/open-questions.md 1.2), so the name is matched, and only the
     * one seen in a real response. A status not listed leaves the target's
     * copy a draft -- the safe side. TBD: later statuses of an authorized
     * request (after a purchase order) may belong here.
     */
    private const AUTHORIZED_STATUS_NAMES = ['AUTHORIZED'];

    public function type(): SyncDocumentType
    {
        return SyncDocumentType::PurchaseRequest;
    }

    public function listPage(EsbConnectionScope $source, SyncPullFilter $filter, int $page, int $limit): SyncListPage
    {
        $result = $source->make(PurchaseRequestSource::class)->listPurchaseRequests(new PurchaseRequestQuery(
            page: $page,
            limit: $limit,
            dateFrom: $filter->dateFrom,
            dateTo: $filter->dateTo,
            branchIds: $filter->branchIds,
        ));

        $items = array_map(
            static fn (PurchaseRequestSummary $summary): SyncListItem => new SyncListItem(
                number: $summary->number,
                date: $summary->date,
                branchId: $summary->branchId,
                branchName: $summary->branchName,
                statusId: $summary->statusId,
                statusName: $summary->statusName,
            ),
            $result->purchaseRequests,
        );

        return new SyncListPage(
            items: $items,
            total: $result->pagination !== null ? $result->pagination->count : count($items),
            hasMorePages: $result->pagination?->hasMorePages() ?? false,
        );
    }

    public function fetch(EsbConnectionScope $source, string $number): array
    {
        $document = $source->make(PurchaseRequestSource::class)->findPurchaseRequest($number);

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode($document), true);

        return $payload;
    }

    public function fingerprint(array $payload): array
    {
        $header = array_intersect_key($payload, array_flip(self::HEADER_FIELDS));
        ksort($header);

        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];
        $headerTemplateId = $payload['templateId'] ?? null;

        $header['lines'] = array_values(array_map(static function (mixed $line) use ($headerTemplateId): array {
            $fields = is_array($line) ? array_intersect_key($line, array_flip(self::LINE_FIELDS)) : [];

            // The line's template decides how it is matched, but it counts
            // only where it differs from the header's: copies pulled before
            // lines carried one keep their hash.
            $lineTemplateId = is_array($line) ? ($line['requestTemplateId'] ?? null) : null;

            if ($lineTemplateId !== null && $lineTemplateId !== $headerTemplateId) {
                $fields['requestTemplateId'] = $lineTemplateId;
            }

            ksort($fields);

            // 24 and 24.0 are the same quantity.
            if (isset($fields['qty']) && is_numeric($fields['qty'])) {
                $fields['qty'] = (float) $fields['qty'];
            }

            return $fields;
        }, $lines));

        return $header;
    }

    /**
     * B1 "match by code" (TODO-sync-transaksi.md Phase 3):
     *
     * - the branch by its code;
     * - the request template by its name on the target branch;
     * - each line by product code, unit and request process name on the
     *   target template, which gives the target's productDetailId and
     *   requestProcessId. The source line only has the source's process id;
     *   its name comes from the source template. Where the source template no
     *   longer shows the line, the process is not guessed.
     *
     * Each line is matched through its own template, or else the header's: a
     * request with no header template still names one on each line, and the
     * lines may come from several templates (staging, 2026-12-08). The
     * target's copy then has no header template either.
     *
     * A line with no template at all -- a request made without one, by import
     * or by hand -- is matched by product code and unit alone, and its request
     * process id is copied as it is (owner, 2026-12-16): the vendor documents
     * process ids as a fixed 0-3 enum, assumed the same in every company. A
     * line with neither a template nor a process is blocked. Whether the ERP
     * takes such a request without a template is to be checked with the first
     * send (TBD).
     *
     * Cost centers and projects have no adapter yet, so a document carrying
     * either is blocked too (TBD). B3 "every status": the source status is not
     * checked.
     *
     * The notes carry "[SYNC <source>: <number>]" so a document on the target
     * can be traced back, and found again after an unsettled send.
     */
    public function resolve(array $payload, string $sourceNumber, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $source = $references->sourceName();
        $target = $references->targetName();

        $date = $this->date($payload, 'date');
        $requiredDate = $this->date($payload, 'requiredDate');

        if ($date === null) {
            $reasons[] = 'The document has no date.';
        }

        if ($requiredDate === null) {
            $reasons[] = 'The document has no required date.';
        }

        if ($this->id($payload, 'costCenterId') !== null) {
            $reasons[] = sprintf(
                'Cost center "%s": matching cost centers in %s is not supported yet.',
                $this->text($payload, 'costCenterName') ?? '#'.$this->id($payload, 'costCenterId'),
                $target,
            );
        }

        if ($this->id($payload, 'projectId') !== null) {
            $reasons[] = sprintf(
                'Project "%s": matching projects in %s is not supported yet.',
                $this->text($payload, 'projectName') ?? '#'.$this->id($payload, 'projectId'),
                $target,
            );
        }

        $marker = sprintf('[SYNC %s: %s]', $source, $sourceNumber);
        $notes = $this->text($payload, 'notes');
        $notes = $notes === null ? $marker : $notes.' '.$marker;

        if (mb_strlen($notes) > self::NOTES_MAX) {
            $reasons[] = sprintf('The notes are too long to add the sync marker (at most %d characters).', self::NOTES_MAX);
        }

        /** @var list<array<string, mixed>> $lines */
        $lines = array_values(array_filter(is_array($payload['lines'] ?? null) ? $payload['lines'] : [], 'is_array'));

        if ($lines === []) {
            $reasons[] = 'The document has no lines.';
        }

        foreach ($lines as $index => $line) {
            if (! is_numeric($line['qty'] ?? null) || (float) $line['qty'] <= 0) {
                $reasons[] = sprintf('Line %d, %s: the quantity must be more than zero.', $index + 1, $this->text($line, 'productCode') ?? '?');
            }
        }

        $sourceBranchId = $this->id($payload, 'branchId');
        $sourceTemplateId = $this->id($payload, 'templateId');
        $branch = null;

        if ($sourceBranchId === null) {
            $reasons[] = 'The document has no branch.';
        } else {
            try {
                $branch = $references->branch($sourceBranchId, $this->text($payload, 'branchName'));
            } catch (UnresolvedReference $unresolved) {
                $reasons[] = $unresolved->getMessage();
            }
        }

        // A template no longer active at the source is left out (owner,
        // 2026-12-16): the document goes without it, and its lines are
        // matched as lines with no template.
        $active = fn (?int $templateId): ?int => $templateId !== null && $sourceBranchId !== null
            && ! $references->sourceTemplateIsActive($sourceBranchId, $templateId) ? null : $templateId;

        $sourceTemplateId = $active($sourceTemplateId);
        $lineTemplateIds = array_map(function (array $line) use ($active, $sourceTemplateId): ?int {
            $own = $this->id($line, 'requestTemplateId');

            // A line's own inactive template does not fall back to the header's.
            return $own === null ? $sourceTemplateId : $active($own);
        }, $lines);

        // Each source template is matched once, however many lines are on it;
        // one that does not match is one reason. Null: it did not match.
        /** @var array<int, ResolvedReference|null> $templates */
        $templates = [];
        $template = function (int $sourceTemplateId) use (&$templates, &$reasons, $references, $sourceBranchId, $branch): ?ResolvedReference {
            if (! array_key_exists($sourceTemplateId, $templates)) {
                try {
                    $templates[$sourceTemplateId] = $references->requestTemplate((int) $sourceBranchId, $sourceTemplateId, $branch);
                } catch (UnresolvedReference $unresolved) {
                    $reasons[] = $unresolved->getMessage();
                    $templates[$sourceTemplateId] = null;
                }
            }

            return $templates[$sourceTemplateId];
        };

        $headerTemplate = null;
        $draftLines = [];

        if ($branch !== null && $sourceBranchId !== null) {
            $headerTemplate = $sourceTemplateId !== null ? $template($sourceTemplateId) : null;

            [$draftLines, $lineReasons] = $this->resolveLines($lines, $lineTemplateIds, $template, $sourceBranchId, $branch, $references, $source, $target);
            array_push($reasons, ...$lineReasons);
        }

        $reasons = array_values(array_unique($reasons));

        if ($reasons !== [] || $branch === null || ($sourceTemplateId !== null && $headerTemplate === null) || $date === null || $requiredDate === null) {
            return SyncResolution::blocked($reasons);
        }

        $draft = new PurchaseRequestDraft(
            branchId: $branch->targetId,
            date: $date,
            requiredDate: $requiredDate,
            lines: $draftLines,
            templateId: $headerTemplate?->targetId,
            notes: $notes,
            costCenterId: null,
            projectId: null,
            isTemplate: ($payload['isTemplate'] ?? false) === true,
        );

        /** @var array<string, mixed> $array */
        $array = json_decode((string) json_encode($draft), true);

        return SyncResolution::ready($array);
    }

    /**
     * Each line through its own template: the line's, or else the header's.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  list<int|null>  $templateIds  the source template of each line
     * @param  callable(int): ?ResolvedReference  $template  matches a source template on the target
     * @return array{0: list<PurchaseRequestDraftLine>, 1: list<string>}
     */
    private function resolveLines(
        array $lines,
        array $templateIds,
        callable $template,
        int $sourceBranchId,
        ResolvedReference $branch,
        ReferenceResolver $references,
        string $source,
        string $target,
    ): array {
        $draftLines = [];
        $reasons = [];
        $seen = [];

        foreach ($lines as $index => $line) {
            $number = $index + 1;
            $code = $this->text($line, 'productCode') ?? '';
            $uom = $this->text($line, 'uomName');
            $productDetailId = $this->id($line, 'productDetailId');
            $processId = $this->id($line, 'requestProcessId');
            $sourceTemplateId = $templateIds[$index] ?? null;

            if ($sourceTemplateId === null) {
                [$draftLine, $reason] = $this->resolveLineWithoutTemplate($line, $number, $code, $uom, $processId, $references, $target, $seen);

                if ($reason !== null) {
                    $reasons[] = $reason;
                } elseif ($draftLine !== null) {
                    $draftLines[] = $draftLine;
                }

                continue;
            }

            $lineTemplate = $template($sourceTemplateId);

            if ($lineTemplate === null) {
                // Its template did not match: that is the reason, once.
                continue;
            }

            $sourceProcess = null;

            foreach ($references->sourceTemplateLines($sourceBranchId, $sourceTemplateId) as $candidate) {
                if ($candidate->productDetailId === $productDetailId && $candidate->requestProcessId === $processId) {
                    $sourceProcess = $candidate->requestProcessName;

                    break;
                }
            }

            if ($sourceProcess === null || trim($sourceProcess) === '') {
                $reasons[] = sprintf(
                    '%s: its request process is no longer on template "%s" at %s, so it cannot be matched in %s.',
                    $this->describe($number, $code, $uom), $lineTemplate->matchedOn, $source, $target,
                );

                continue;
            }

            $matches = array_values(array_filter(
                $references->targetTemplateLines($branch->targetId, $lineTemplate->targetId),
                fn (PurchaseRequestTemplateLine $candidate): bool => ReferenceResolver::normalise($candidate->productCode) === ReferenceResolver::normalise($code)
                    && ReferenceResolver::normalise($candidate->uomName) === ReferenceResolver::normalise($uom)
                    && ReferenceResolver::normalise($candidate->requestProcessName) === ReferenceResolver::normalise($sourceProcess),
            ));

            $described = $this->describe($number, $code, $uom, $sourceProcess);
            $templateName = $lineTemplate->targetLabel ?? $lineTemplate->matchedOn;

            if ($matches === []) {
                $reasons[] = sprintf('%s: not on template "%s" for branch %s in %s.', $described, $templateName, $branch->matchedOn, $target);

                continue;
            }

            if (count($matches) > 1) {
                $reasons[] = sprintf('%s: on template "%s" for branch %s in %s %d times.', $described, $templateName, $branch->matchedOn, $target, count($matches));

                continue;
            }

            $key = $matches[0]->productDetailId.':'.$matches[0]->requestProcessId;

            if (isset($seen[$key])) {
                $reasons[] = sprintf('%s: matches the same product in %s as line %d.', $described, $target, $seen[$key]);

                continue;
            }

            $seen[$key] = $number;

            $draftLines[] = new PurchaseRequestDraftLine(
                productDetailId: $matches[0]->productDetailId,
                requestProcessId: $matches[0]->requestProcessId,
                qty: is_numeric($line['qty'] ?? null) ? (float) $line['qty'] : 0.0,
                notes: $this->text($line, 'notes'),
            );
        }

        return [$draftLines, $reasons];
    }

    /**
     * A line with no template: the target product by code and unit, the
     * source's request process id as it is.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, int>  $seen  target product:process => the line that took it
     * @return array{0: PurchaseRequestDraftLine|null, 1: string|null}
     */
    private function resolveLineWithoutTemplate(
        array $line,
        int $number,
        string $code,
        ?string $uom,
        ?int $processId,
        ReferenceResolver $references,
        string $target,
        array &$seen,
    ): array {
        $described = $this->describe($number, $code, $uom);

        if ($processId === null) {
            return [null, sprintf('%s: it has neither a request template nor a request process, so it cannot be matched in %s.', $described, $target)];
        }

        if ($code === '' || $uom === null) {
            return [null, sprintf('%s: it has no product code or unit, so it cannot be matched in %s.', $described, $target)];
        }

        try {
            $productDetailId = $references->productDetail($code, $uom)->targetId;
        } catch (UnresolvedReference $unresolved) {
            return [null, $described.': '.$unresolved->getMessage()];
        }

        $key = $productDetailId.':'.$processId;

        if (isset($seen[$key])) {
            return [null, sprintf('%s: matches the same product in %s as line %d.', $described, $target, $seen[$key])];
        }

        $seen[$key] = $number;

        return [new PurchaseRequestDraftLine(
            productDetailId: $productDetailId,
            requestProcessId: $processId,
            qty: is_numeric($line['qty'] ?? null) ? (float) $line['qty'] : 0.0,
            notes: $this->text($line, 'notes'),
        ), null];
    }

    private function describe(int $number, string $code, ?string $uom, ?string $process = null): string
    {
        $details = array_filter([$uom, $process], static fn (?string $part): bool => $part !== null && $part !== '');

        return sprintf('Line %d, %s', $number, $code).($details === [] ? '' : ' ('.implode(', ', $details).')');
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function text(array $values, string $key): ?string
    {
        $value = $values[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function id(array $values, string $key): ?int
    {
        $value = $values[$key] ?? null;

        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * YYYY-MM-DD, the format the create is assumed to take
     * (PurchaseRequestDraft).
     *
     * @param  array<string, mixed>  $values
     */
    private function date(array $values, string $key): ?string
    {
        $value = $this->text($values, $key);

        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? substr($value, 0, 10) : null;
    }

    public function create(EsbConnectionScope $target, array $draft): ?string
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = is_array($draft['lines'] ?? null) ? array_values($draft['lines']) : [];

        return $target->make(PurchaseRequestSource::class)->createPurchaseRequest(new PurchaseRequestDraft(
            branchId: (int) ($draft['branchId'] ?? 0),
            date: (string) ($draft['date'] ?? ''),
            requiredDate: (string) ($draft['requiredDate'] ?? ''),
            lines: array_map(static fn (array $line): PurchaseRequestDraftLine => new PurchaseRequestDraftLine(
                productDetailId: (int) ($line['productDetailId'] ?? 0),
                requestProcessId: (int) ($line['requestProcessId'] ?? 0),
                qty: is_numeric($line['qty'] ?? null) ? (float) $line['qty'] : 0.0,
                notes: is_string($line['notes'] ?? null) ? $line['notes'] : null,
            ), $lines),
            templateId: is_int($draft['templateId'] ?? null) ? $draft['templateId'] : null,
            notes: is_string($draft['notes'] ?? null) ? $draft['notes'] : null,
            costCenterId: is_int($draft['costCenterId'] ?? null) ? $draft['costCenterId'] : null,
            projectId: is_int($draft['projectId'] ?? null) ? $draft['projectId'] : null,
            isTemplate: ($draft['isTemplate'] ?? false) === true,
        ));
    }

    public function authorize(EsbConnectionScope $target, string $number): void
    {
        $target->make(PurchaseRequestSource::class)->decidePurchaseRequest($number, ApprovalDecision::Authorize);
    }

    public function isAuthorizedAtSource(SyncDocument $document): bool
    {
        return in_array(ReferenceResolver::normalise($document->source_status_name), self::AUTHORIZED_STATUS_NAMES, true);
    }
}
