<?php

namespace App\Sync\Types;

use App\Domain\Canonical\ApprovalDecision;
use App\Domain\Canonical\DisbursementCarryOver;
use App\Domain\Canonical\DisbursementDraft;
use App\Domain\Canonical\DisbursementDraftLine;
use App\Domain\Canonical\DisbursementPaymentMethod;
use App\Domain\Canonical\DisbursementQuery;
use App\Domain\Canonical\DisbursementSummary;
use App\Http\Requests\Disbursements\SaveDisbursementRequest;
use App\Integrations\Contracts\DisbursementSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\EsbContext;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbNotFoundException;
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
use Illuminate\Support\Str;

/**
 * Disbursements, the third transaction the sync carries (B2,
 * TODO-sync-transaksi.md Phase 5.1).
 *
 * Attachments are not synced, nor the purchase payments and supplier
 * settlements made against a disbursement: those are documents of their own.
 */
final class DisbursementSync implements SyncableDocument
{
    /**
     * Header fields a create would carry (DisbursementDraft plus the bank
     * details), and the cost center and project, which block a send while
     * they cannot be matched. Names, totals and linked documents are the
     * source's own.
     */
    private const HEADER_FIELDS = [
        'number', 'date', 'branchId', 'paymentId', 'cashBankCoaNo', 'supplierId', 'currencyId', 'rate',
        'creditTerm', 'invoiceDueDate', 'reference', 'notes', 'bankName', 'bankAccountName',
        'bankAccountNumber', 'costCenter', 'project',
    ];

    private const LINE_FIELDS = ['branchId', 'coaNo', 'description', 'amount'];

    /**
     * Source status names that mean "authorized" (B4). The vendor documents
     * the disbursement statuses (DisbursementQuery::STATUSES): 3 is
     * "Authorized".
     */
    private const AUTHORIZED_STATUS_NAMES = ['AUTHORIZED'];

    public function type(): SyncDocumentType
    {
        return SyncDocumentType::Disbursement;
    }

    /**
     * The list takes one branch. A pull for one branch asks for it; a pull
     * for several reads every branch and keeps theirs.
     */
    public function listPage(EsbConnectionScope $source, SyncPullFilter $filter, int $page, int $limit): SyncListPage
    {
        $result = $source->make(DisbursementSource::class)->listDisbursements(new DisbursementQuery(
            page: $page,
            limit: min($limit, DisbursementQuery::MAX_LIMIT),
            dateFrom: $filter->dateFrom,
            dateTo: $filter->dateTo,
            branchId: count($filter->branchIds) === 1 ? $filter->branchIds[0] : null,
        ));

        $summaries = count($filter->branchIds) > 1
            ? array_values(array_filter(
                $result->disbursements,
                static fn (DisbursementSummary $summary): bool => in_array($summary->branchId, $filter->branchIds, true),
            ))
            : $result->disbursements;

        $items = array_map(
            static fn (DisbursementSummary $summary): SyncListItem => new SyncListItem(
                number: $summary->number,
                date: $summary->date,
                branchId: $summary->branchId,
                branchName: $summary->branchName,
                statusId: $summary->statusId,
                statusName: $summary->statusName,
            ),
            $summaries,
        );

        return new SyncListPage(
            items: $items,
            total: $result->pagination !== null ? $result->pagination->count : count($items),
            hasMorePages: $result->pagination?->hasMorePages() ?? false,
        );
    }

    public function fetch(EsbConnectionScope $source, string $number): array
    {
        $disbursement = $source->make(DisbursementSource::class)->findDisbursement($number);

        if ($disbursement === null) {
            // Listed a moment ago, answered with none: as good as not found.
            throw new EsbNotFoundException(new EsbContext(
                correlationId: (string) Str::uuid(),
                operation: 'disbursements.view',
                family: EsbFamily::Core,
                connection: $source->name(),
            ));
        }

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) json_encode($disbursement), true);

        return $payload;
    }

    public function fingerprint(array $payload): array
    {
        $header = array_intersect_key($payload, array_flip(self::HEADER_FIELDS));

        if (isset($header['rate']) && is_numeric($header['rate'])) {
            $header['rate'] = (float) $header['rate'];
        }

        ksort($header);

        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];

        $header['lines'] = array_values(array_map(static function (mixed $line): array {
            $fields = is_array($line) ? array_intersect_key($line, array_flip(self::LINE_FIELDS)) : [];
            ksort($fields);

            if (isset($fields['amount']) && is_numeric($fields['amount'])) {
                $fields['amount'] = (float) $fields['amount'];
            }

            return $fields;
        }, $lines));

        return $header;
    }

    /**
     * B1 "match by code" (TODO-sync-transaksi.md Phase 5.1):
     *
     * - the branch, of the header and of each line, by its code;
     * - the currency by its sign;
     * - the supplier by its code;
     * - account numbers -- each line's and the cash / bank account -- as
     *   they are, each of which must be an active account on the target.
     *
     * Cash needs the cash / bank account and takes no credit term or
     * reference; credit needs the supplier. The bank details are text and go
     * across as they are. A cost center or project blocks the document while
     * neither has an adapter (TBD). B3 "every status": the source status is
     * not checked.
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

        $payment = DisbursementPaymentMethod::tryFrom($this->id($payload, 'paymentId') ?? 0);

        if ($payment === null) {
            $reasons[] = sprintf('Payment method "%s" is neither cash nor credit.', $this->text($payload, 'paymentName') ?? '?');
        }

        if (($costCenter = $this->text($payload, 'costCenter')) !== null) {
            $reasons[] = sprintf('Cost center "%s": matching cost centers in %s is not supported yet.', $costCenter, $target);
        }

        if (($project = $this->text($payload, 'project')) !== null) {
            $reasons[] = sprintf('Project "%s": matching projects in %s is not supported yet.', $project, $target);
        }

        if ($this->amount($payload, 'rate') <= 0) {
            $reasons[] = 'The rate must be more than zero.';
        }

        $marker = sprintf('[SYNC %s: %s]', $references->sourceName(), $sourceNumber);
        $notes = $this->text($payload, 'notes');
        $notes = $notes === null ? $marker : $notes.' '.$marker;

        if (mb_strlen($notes) > SaveDisbursementRequest::NOTES_MAX) {
            $reasons[] = sprintf('The notes are too long to add the sync marker (at most %d characters).', SaveDisbursementRequest::NOTES_MAX);
        }

        $branch = $this->reference(
            $this->id($payload, 'branchId'),
            'The document has no branch.',
            fn (int $id): ResolvedReference => $references->branch($id, $this->text($payload, 'branchName')),
            $reasons,
        );

        $currency = $this->reference(
            $this->id($payload, 'currencyId'),
            'The document has no currency.',
            fn (int $id): ResolvedReference => $references->currency($id, $this->text($payload, 'currencyName')),
            $reasons,
        );

        $supplierId = $this->id($payload, 'supplierId');
        $supplier = null;

        if ($supplierId === null) {
            if ($payment === DisbursementPaymentMethod::Credit) {
                $reasons[] = 'A credit disbursement needs the supplier it is owed to.';
            }
        } else {
            $supplier = $this->reference(
                $supplierId,
                '',
                fn (int $id): ResolvedReference => $references->supplier($id, $this->text($payload, 'supplierName')),
                $reasons,
            );
        }

        $cashBankCoaNo = $payment === DisbursementPaymentMethod::Cash ? $this->text($payload, 'cashBankCoaNo') : null;

        if ($payment === DisbursementPaymentMethod::Cash) {
            if ($cashBankCoaNo === null) {
                $reasons[] = 'A cash disbursement needs the cash / bank account it is paid from.';
            } else {
                try {
                    $references->account($cashBankCoaNo);
                } catch (UnresolvedReference $unresolved) {
                    $reasons[] = 'Cash / bank account: '.$unresolved->getMessage();
                }
            }
        }

        /** @var list<array<string, mixed>> $lines */
        $lines = array_values(array_filter(is_array($payload['lines'] ?? null) ? $payload['lines'] : [], 'is_array'));

        if ($lines === []) {
            $reasons[] = 'The document has no lines.';
        }

        $draftLines = [];

        foreach ($lines as $index => $line) {
            [$draftLine, $lineReasons] = $this->resolveLine($index + 1, $line, $references);
            array_push($reasons, ...$lineReasons);

            if ($draftLine !== null) {
                $draftLines[] = $draftLine;
            }
        }

        $reasons = array_values(array_unique($reasons));

        if ($reasons !== [] || $date === null || $payment === null || $branch === null || $currency === null) {
            return SyncResolution::blocked($reasons);
        }

        $cash = $payment === DisbursementPaymentMethod::Cash;

        $draft = new DisbursementDraft(
            date: $date,
            branchId: $branch->targetId,
            payment: $payment,
            currencyId: $currency->targetId,
            rate: $this->number($payload, 'rate'),
            cashBankCoaNo: $cashBankCoaNo,
            supplierId: $supplier?->targetId,
            creditTerm: $cash ? null : $this->count($payload, 'creditTerm'),
            reference: $cash ? null : $this->text($payload, 'reference'),
            invoiceDueDate: $this->date($payload, 'invoiceDueDate'),
            notes: $notes,
            lines: $draftLines,
        );

        /** @var array<string, mixed> $array */
        $array = json_decode((string) json_encode($draft), true);

        return SyncResolution::ready([
            ...$array,
            'bankName' => $this->text($payload, 'bankName'),
            'bankAccountName' => $this->text($payload, 'bankAccountName'),
            'bankAccountNumber' => $this->text($payload, 'bankAccountNumber'),
        ]);
    }

    /**
     * @param  callable(int): ResolvedReference  $resolve
     * @param  list<string>  $reasons
     */
    private function reference(?int $sourceId, string $missing, callable $resolve, array &$reasons): ?ResolvedReference
    {
        if ($sourceId === null) {
            $reasons[] = $missing;

            return null;
        }

        try {
            return $resolve($sourceId);
        } catch (UnresolvedReference $unresolved) {
            $reasons[] = $unresolved->getMessage();

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array{0: DisbursementDraftLine|null, 1: list<string>}
     */
    private function resolveLine(int $number, array $line, ReferenceResolver $references): array
    {
        $reasons = [];
        $prefix = sprintf('Line %d: ', $number);

        $description = $this->text($line, 'description');

        if ($description === null) {
            $reasons[] = $prefix.'it has no description.';
        } elseif (mb_strlen($description) > SaveDisbursementRequest::DESCRIPTION_MAX) {
            $reasons[] = $prefix.sprintf('its description is longer than %d characters.', SaveDisbursementRequest::DESCRIPTION_MAX);
        }

        if (! is_numeric($line['amount'] ?? null)) {
            $reasons[] = $prefix.'it has no amount.';
        }

        $branch = null;
        $sourceBranchId = $this->id($line, 'branchId');

        if ($sourceBranchId === null) {
            $reasons[] = $prefix.'it has no branch.';
        } else {
            try {
                $branch = $references->branch($sourceBranchId, $this->text($line, 'branchName'));
            } catch (UnresolvedReference $unresolved) {
                // The header's branch on a line is one reason, not two.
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

        if ($reasons !== [] || $branch === null || $coaNo === null || $description === null) {
            return [null, $reasons];
        }

        return [new DisbursementDraftLine(
            branchId: $branch->targetId,
            coaNo: $coaNo,
            description: $description,
            amount: $this->number($line, 'amount'),
        ), []];
    }

    public function create(EsbConnectionScope $target, array $draft): ?string
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = is_array($draft['lines'] ?? null) ? array_values($draft['lines']) : [];

        return $target->make(DisbursementSource::class)->createDisbursement(
            new DisbursementDraft(
                date: (string) ($draft['date'] ?? ''),
                branchId: (int) ($draft['branchId'] ?? 0),
                payment: DisbursementPaymentMethod::from((int) ($draft['payment'] ?? 0)),
                currencyId: (int) ($draft['currencyId'] ?? 0),
                rate: $this->number($draft, 'rate'),
                cashBankCoaNo: $this->text($draft, 'cashBankCoaNo'),
                supplierId: $this->id($draft, 'supplierId'),
                creditTerm: $this->count($draft, 'creditTerm'),
                reference: $this->text($draft, 'reference'),
                invoiceDueDate: $this->text($draft, 'invoiceDueDate'),
                notes: $this->text($draft, 'notes'),
                lines: array_map(fn (array $line): DisbursementDraftLine => new DisbursementDraftLine(
                    branchId: (int) ($line['branchId'] ?? 0),
                    coaNo: (string) ($line['coaNo'] ?? ''),
                    description: (string) ($line['description'] ?? ''),
                    amount: $this->number($line, 'amount'),
                ), $lines),
            ),
            new DisbursementCarryOver(
                bankName: $this->text($draft, 'bankName'),
                bankAccountName: $this->text($draft, 'bankAccountName'),
                bankAccountNumber: $this->text($draft, 'bankAccountNumber'),
            ),
        );
    }

    public function authorize(EsbConnectionScope $target, string $number): void
    {
        $target->make(DisbursementSource::class)->decideDisbursement($number, ApprovalDecision::Authorize);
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
     * The amount as a whole number where it is one, so 1 is sent as 1, not
     * 1.0.
     *
     * @param  array<string, mixed>  $values
     */
    private function number(array $values, string $key): int|float
    {
        $amount = $this->amount($values, $key);

        return floor($amount) === $amount && abs($amount) < PHP_INT_MAX ? (int) $amount : $amount;
    }

    /**
     * A whole number of zero or more (a credit term), or null.
     *
     * @param  array<string, mixed>  $values
     */
    private function count(array $values, string $key): ?int
    {
        $value = $values[$key] ?? null;

        return is_int($value) && $value >= 0 ? $value : null;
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
