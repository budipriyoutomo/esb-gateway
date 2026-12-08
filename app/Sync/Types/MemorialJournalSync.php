<?php

namespace App\Sync\Types;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\MemorialJournalDraft;
use App\Domain\Canonical\MemorialJournalDraftLine;
use App\Domain\Canonical\MemorialJournalQuery;
use App\Domain\Canonical\MemorialJournalSummary;
use App\Http\Requests\Accounting\SaveMemorialJournalRequest;
use App\Integrations\Contracts\MemorialJournalSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\EsbContext;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbNotFoundException;
use App\Models\SyncDocument;
use App\Sync\ReferenceResolver;
use App\Sync\SyncableDocument;
use App\Sync\SyncDocumentType;
use App\Sync\SyncListItem;
use App\Sync\SyncListPage;
use App\Sync\SyncPullFilter;
use App\Sync\SyncResolution;
use App\Sync\UnresolvedReference;
use Illuminate\Support\Str;

/**
 * Memorial journals -- manual journal entries -- the second transaction the
 * sync carries (B2, TODO-sync-transaksi.md Phase 5.1).
 *
 * A journal has no branch of its own: each line has a branch, an account, a
 * currency and a rate, so a pull cannot be narrowed to branches
 * (SyncDocumentType::filtersByBranch()).
 */
final class MemorialJournalSync implements SyncableDocument
{
    private const HEADER_FIELDS = ['number', 'date', 'notes'];

    /**
     * Line fields a create would carry (MemorialJournalDraftLine), plus the
     * cost center and project, which block a send while they cannot be
     * matched. Names and account descriptions are the source's labels.
     */
    private const LINE_FIELDS = ['branchId', 'coaNo', 'currencyId', 'rate', 'debit', 'credit', 'notes', 'costCenter', 'project'];

    private const AMOUNT_FIELDS = ['rate', 'debit', 'credit'];

    /**
     * Source status names that mean "authorized" (B4). The vendor documents
     * the memorial journal statuses (MemorialJournalQuery::STATUSES):
     * 3 is "Authorized".
     */
    private const AUTHORIZED_STATUS_NAMES = ['AUTHORIZED'];

    public function type(): SyncDocumentType
    {
        return SyncDocumentType::MemorialJournal;
    }

    /**
     * The list takes no branch filter; the pull request refuses one.
     */
    public function listPage(EsbConnectionScope $source, SyncPullFilter $filter, int $page, int $limit): SyncListPage
    {
        $result = $source->make(MemorialJournalSource::class)->listJournals(new MemorialJournalQuery(
            page: $page,
            limit: min($limit, MemorialJournalQuery::MAX_LIMIT),
            dateFrom: $filter->dateFrom,
            dateTo: $filter->dateTo,
        ));

        $items = array_map(
            static fn (MemorialJournalSummary $summary): SyncListItem => new SyncListItem(
                number: $summary->number,
                date: $summary->date,
                statusId: $summary->statusId,
                statusName: $summary->statusName,
            ),
            $result->journals,
        );

        return new SyncListPage(
            items: $items,
            total: $result->pagination !== null ? $result->pagination->count : count($items),
            hasMorePages: $result->pagination?->hasMorePages() ?? false,
        );
    }

    public function fetch(EsbConnectionScope $source, string $number): array
    {
        $journal = $source->make(MemorialJournalSource::class)->findJournal($number);

        if ($journal === null) {
            // Listed a moment ago, answered with none: as good as not found.
            throw new EsbNotFoundException(new EsbContext(
                correlationId: (string) Str::uuid(),
                operation: 'memorial-journals.view',
                family: EsbFamily::Core,
                connection: $source->name(),
            ));
        }

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode($journal), true);

        return $payload;
    }

    public function fingerprint(array $payload): array
    {
        $header = array_intersect_key($payload, array_flip(self::HEADER_FIELDS));
        ksort($header);

        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];

        $header['lines'] = array_values(array_map(static function (mixed $line): array {
            $fields = is_array($line) ? array_intersect_key($line, array_flip(self::LINE_FIELDS)) : [];
            ksort($fields);

            // 500000 and 500000.0 are the same amount.
            foreach (self::AMOUNT_FIELDS as $field) {
                if (isset($fields[$field]) && is_numeric($fields[$field])) {
                    $fields[$field] = (float) $fields[$field];
                }
            }

            return $fields;
        }, $lines));

        return $header;
    }

    /**
     * B1 "match by code" (TODO-sync-transaksi.md Phase 5.1), per line:
     *
     * - the branch by its code;
     * - the currency by its sign;
     * - the account number as it is, which must be an active account on the
     *   target.
     *
     * A line is on exactly one side, with a rate above zero. Whether the
     * lines balance is the ERP's to judge, as on the gateway's own form.
     * Cost centers and projects have no adapter yet, so a line carrying
     * either is blocked (TBD). B3 "every status": the source status is not
     * checked.
     *
     * The notes carry "[SYNC <source>: <number>]".
     */
    public function resolve(array $payload, string $sourceNumber, ReferenceResolver $references): SyncResolution
    {
        $reasons = [];
        $target = $references->targetName();

        $date = $this->date($payload, 'date');

        if ($date === null) {
            $reasons[] = 'The document has no date.';
        }

        $marker = sprintf('[SYNC %s: %s]', $references->sourceName(), $sourceNumber);
        $notes = $this->text($payload, 'notes');
        $notes = $notes === null ? $marker : $notes.' '.$marker;

        if (mb_strlen($notes) > SaveMemorialJournalRequest::NOTES_MAX) {
            $reasons[] = sprintf('The notes are too long to add the sync marker (at most %d characters).', SaveMemorialJournalRequest::NOTES_MAX);
        }

        /** @var list<array<string, mixed>> $lines */
        $lines = array_values(array_filter(is_array($payload['lines'] ?? null) ? $payload['lines'] : [], 'is_array'));

        if ($lines === []) {
            $reasons[] = 'The document has no lines.';
        }

        $draftLines = [];

        foreach ($lines as $index => $line) {
            [$draftLine, $lineReasons] = $this->resolveLine($index + 1, $line, $references, $target);
            array_push($reasons, ...$lineReasons);

            if ($draftLine !== null) {
                $draftLines[] = $draftLine;
            }
        }

        if ($reasons !== [] || $date === null) {
            return SyncResolution::blocked(array_values(array_unique($reasons)));
        }

        $draft = new MemorialJournalDraft(date: $date, notes: $notes, lines: $draftLines);

        /** @var array<string, mixed> $array */
        $array = json_decode((string) json_encode($draft), true);

        return SyncResolution::ready($array);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{0: MemorialJournalDraftLine|null, 1: list<string>}
     */
    private function resolveLine(int $number, array $line, ReferenceResolver $references, string $target): array
    {
        $reasons = [];
        $prefix = sprintf('Line %d: ', $number);

        if (($costCenter = $this->text($line, 'costCenter')) !== null) {
            $reasons[] = $prefix.sprintf('cost center "%s": matching cost centers in %s is not supported yet.', $costCenter, $target);
        }

        if (($project = $this->text($line, 'project')) !== null) {
            $reasons[] = $prefix.sprintf('project "%s": matching projects in %s is not supported yet.', $project, $target);
        }

        $debit = $this->amount($line, 'debit');
        $credit = $this->amount($line, 'credit');

        if ($debit < 0 || $credit < 0) {
            $reasons[] = $prefix.'an amount is below zero.';
        } elseif ($debit > 0 && $credit > 0) {
            $reasons[] = $prefix.'it has both a debit and a credit amount.';
        } elseif ($debit == 0 && $credit == 0) {
            $reasons[] = $prefix.'it has neither a debit nor a credit amount.';
        }

        $rate = $this->amount($line, 'rate');

        if ($rate <= 0) {
            $reasons[] = $prefix.'the rate must be more than zero.';
        }

        $lineNotes = $this->text($line, 'notes');

        if ($lineNotes !== null && mb_strlen($lineNotes) > SaveMemorialJournalRequest::LINE_NOTES_MAX) {
            $reasons[] = $prefix.sprintf('its notes are longer than %d characters.', SaveMemorialJournalRequest::LINE_NOTES_MAX);
        }

        $branch = null;
        $sourceBranchId = $this->id($line, 'branchId');

        if ($sourceBranchId === null) {
            $reasons[] = $prefix.'it has no branch.';
        } else {
            try {
                $branch = $references->branch($sourceBranchId, $this->text($line, 'branchName'));
            } catch (UnresolvedReference $unresolved) {
                // The same branch on every line is one reason, not one per line.
                $reasons[] = $unresolved->getMessage();
            }
        }

        $currency = null;
        $sourceCurrencyId = $this->id($line, 'currencyId');

        if ($sourceCurrencyId === null) {
            $reasons[] = $prefix.'it has no currency.';
        } else {
            try {
                $currency = $references->currency($sourceCurrencyId, $this->text($line, 'currencyName'));
            } catch (UnresolvedReference $unresolved) {
                $reasons[] = $unresolved->getMessage();
            }
        }

        $coaNo = $this->text($line, 'coaNo');

        if ($coaNo === null) {
            $reasons[] = $prefix.'it has no account.';
        } else {
            try {
                $references->account($coaNo);
            } catch (UnresolvedReference $unresolved) {
                $reasons[] = $prefix.$unresolved->getMessage();
            }
        }

        if ($reasons !== [] || $branch === null || $currency === null || $coaNo === null) {
            return [null, $reasons];
        }

        return [new MemorialJournalDraftLine(
            id: null,
            branchId: $branch->targetId,
            coaNo: $coaNo,
            currencyId: $currency->targetId,
            rate: $this->number($line, 'rate'),
            debit: $debit > 0 ? $this->number($line, 'debit') : null,
            credit: $credit > 0 ? $this->number($line, 'credit') : null,
            notes: $lineNotes,
        ), []];
    }

    public function create(EsbConnectionScope $target, array $draft): ?string
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = is_array($draft['lines'] ?? null) ? array_values($draft['lines']) : [];

        return $target->make(MemorialJournalSource::class)->createJournal(new MemorialJournalDraft(
            date: (string) ($draft['date'] ?? ''),
            notes: is_string($draft['notes'] ?? null) ? $draft['notes'] : null,
            lines: array_map(fn (array $line): MemorialJournalDraftLine => new MemorialJournalDraftLine(
                id: null,
                branchId: (int) ($line['branchId'] ?? 0),
                coaNo: (string) ($line['coaNo'] ?? ''),
                currencyId: (int) ($line['currencyId'] ?? 0),
                rate: $this->number($line, 'rate'),
                debit: is_numeric($line['debit'] ?? null) ? $this->number($line, 'debit') : null,
                credit: is_numeric($line['credit'] ?? null) ? $this->number($line, 'credit') : null,
                notes: is_string($line['notes'] ?? null) ? $line['notes'] : null,
            ), $lines),
        ));
    }

    public function authorize(EsbConnectionScope $target, string $number): void
    {
        $target->make(MemorialJournalSource::class)->decideJournal($number, ApprovalDecision::Authorize);
    }

    public function isAuthorizedAtSource(SyncDocument $document): bool
    {
        return in_array(ReferenceResolver::normalise($document->source_status_name), self::AUTHORIZED_STATUS_NAMES, true);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function amount(array $values, string $key): float
    {
        return is_numeric($values[$key] ?? null) ? (float) $values[$key] : 0.0;
    }

    /**
     * The amount as a whole number where it is one, so 500000 is sent as
     * 500000, not 500000.0.
     *
     * @param  array<string, mixed>  $values
     */
    private function number(array $values, string $key): int|float
    {
        $amount = $this->amount($values, $key);

        return floor($amount) === $amount && abs($amount) < PHP_INT_MAX ? (int) $amount : $amount;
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
     * @param  array<string, mixed>  $values
     */
    private function date(array $values, string $key): ?string
    {
        $value = $this->text($values, $key);

        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? substr($value, 0, 10) : null;
    }
}
