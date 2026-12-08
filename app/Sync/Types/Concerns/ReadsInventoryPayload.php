<?php

namespace App\Sync\Types\Concerns;

use App\Domain\Canonical\Branch;
use App\Domain\Canonical\InventoryDocumentSummary;
use App\Integrations\Contracts\PurchaseRequestSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Sync\ReferenceResolver;
use App\Sync\ResolvedReference;
use App\Sync\SyncListItem;
use App\Sync\UnresolvedReference;

/**
 * What the inventory document types (goods transfer request, item journal,
 * simple transfer) share: reading their stored payload, and telling list rows
 * apart by the origin branch's name where the list gives no branch id.
 */
trait ReadsInventoryPayload
{
    /**
     * The source's branches, read once per connection.
     *
     * @var array<string, list<Branch>>
     */
    private array $sourceBranches = [];

    /**
     * @return list<Branch>
     */
    private function branchesOf(EsbConnectionScope $source): array
    {
        return $this->sourceBranches[$source->name()] ??= $source->make(PurchaseRequestSource::class)->listBranches();
    }

    /**
     * Upper-cased name => id of the source's branches; only those listed when
     * a list is given.
     *
     * @param  list<int>|null  $only
     * @return array<string, int>
     */
    private function branchIdsByName(EsbConnectionScope $source, ?array $only = null): array
    {
        $ids = [];

        foreach ($this->branchesOf($source) as $branch) {
            if ($only === null || in_array($branch->id, $only, true)) {
                $ids[ReferenceResolver::normalise($branch->name)] = $branch->id;
            }
        }

        return $ids;
    }

    /**
     * A list row as a pull item, or null when it is not a document yet (no
     * number).
     */
    private function listItem(InventoryDocumentSummary $summary, ?int $branchId, ?string $branchName): ?SyncListItem
    {
        if ($summary->number === null) {
            return null;
        }

        return new SyncListItem(
            number: $summary->number,
            date: $summary->date,
            branchId: $branchId,
            branchName: $branchName,
            statusId: $summary->statusId,
            statusName: $summary->statusName,
        );
    }

    /**
     * @param  callable(int): ResolvedReference  $resolve
     * @param  list<string>  $reasons
     */
    private function reference(?int $sourceId, string $missing, callable $resolve, array &$reasons): ?ResolvedReference
    {
        if ($sourceId === null) {
            if ($missing !== '') {
                $reasons[] = $missing;
            }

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
     * The target product detail of a stored line: by the line's own code, or
     * by the code the source gives its product detail.
     *
     * @param  array<string, mixed>  $line
     * @param  list<string>  $reasons
     */
    private function lineProduct(array $line, string $prefix, ?int $sourceBranchId, ReferenceResolver $references, array &$reasons): ?ResolvedReference
    {
        $code = $this->text($line, 'productCode');
        $unit = $this->text($line, 'unit');
        $detailId = $this->id($line, 'productDetailId');

        if ($unit === null || ($code === null && $detailId === null)) {
            $reasons[] = $prefix.'it has no product code or unit.';

            return null;
        }

        try {
            $code ??= $references->sourceProductCode((int) $detailId, $this->id($line, 'productId'), $sourceBranchId, $this->text($line, 'productName'));

            return $references->productDetail($code, $unit);
        } catch (UnresolvedReference $unresolved) {
            $reasons[] = $prefix.$unresolved->getMessage();

            return null;
        }
    }

    /**
     * "CODE (UNIT)" of a line lineProduct() matched, for a reason. The match
     * is "<code> <unit>", with the line's own unit.
     *
     * @param  array<string, mixed>  $line
     */
    private function productLabel(array $line, ResolvedReference $product): string
    {
        $unit = (string) $this->text($line, 'unit');
        $code = $this->text($line, 'productCode')
            ?? mb_substr($product->matchedOn, 0, max(0, mb_strlen($product->matchedOn) - mb_strlen($unit) - 1));

        return sprintf('%s (%s)', $code, $unit);
    }

    /**
     * The notes with the sync marker, and a reason when they no longer fit.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $reasons
     */
    private function markedNotes(array $payload, string $sourceNumber, ReferenceResolver $references, int $max, array &$reasons): string
    {
        $marker = sprintf('[SYNC %s: %s]', $references->sourceName(), $sourceNumber);
        $notes = $this->text($payload, 'notes');
        $notes = $notes === null ? $marker : $notes.' '.$marker;

        if (mb_strlen($notes) > $max) {
            $reasons[] = sprintf('The notes are too long to add the sync marker (at most %d characters).', $max);
        }

        return $notes;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function side(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;

        if (! is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function lines(array $payload): array
    {
        /** @var list<array<string, mixed>> $lines */
        $lines = array_values(array_filter(is_array($payload['lines'] ?? null) ? $payload['lines'] : [], 'is_array'));

        return $lines;
    }

    /**
     * Line fields for a fingerprint, quantities as floats.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $fields
     * @param  list<string>  $numbers
     * @return list<array<string, mixed>>
     */
    private function fingerprintLines(array $payload, array $fields, array $numbers): array
    {
        return array_map(static function (array $line) use ($fields, $numbers): array {
            $kept = array_intersect_key($line, array_flip($fields));
            ksort($kept);

            foreach ($numbers as $number) {
                if (isset($kept[$number]) && is_numeric($kept[$number])) {
                    $kept[$number] = (float) $kept[$number];
                }
            }

            return $kept;
        }, $this->lines($payload));
    }

    /**
     * The quantity as a whole number where it is one, so 20 is sent as 20,
     * not 20.0.
     */
    private function whole(float $quantity): int|float
    {
        return floor($quantity) === $quantity && abs($quantity) < PHP_INT_MAX ? (int) $quantity : $quantity;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function number(array $values, string $key): ?float
    {
        $value = $values[$key] ?? null;

        return is_numeric($value) ? (float) $value : null;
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
