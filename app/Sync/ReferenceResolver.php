<?php

namespace App\Sync;

use App\Domain\Canonical\Branch;
use App\Domain\Canonical\PurchaseRequestTemplateLine;
use App\Domain\Canonical\RequestTemplate;
use App\Integrations\Contracts\PurchaseRequestSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\SyncReferenceMapping;
use Illuminate\Database\Eloquent\Builder;

/**
 * Matches a source connection's references on the target connection
 * (TODO-sync-transaksi.md Phase 3).
 *
 * B1 was answered "match by code": no source id is sent to the target as it
 * is. A branch is matched by its code and a request template by its name on
 * the target branch; both are remembered in sync_reference_map for the
 * connection pair. Template lines are read per validation, not remembered:
 * they carry the target's productDetailId and requestProcessId, and a
 * template's lines change more often than branches do.
 *
 * Built for one validation run. Every list is read at most once per run.
 * Only reads, from both connections.
 */
final class ReferenceResolver
{
    public const BRANCH = 'branch';

    public const REQUEST_TEMPLATE = 'request-template';

    private readonly PurchaseRequestSource $sourceRequests;

    private readonly PurchaseRequestSource $targetRequests;

    /** @var array<string, list<Branch>> */
    private array $branches = [];

    /** @var array<string, list<RequestTemplate>> */
    private array $templates = [];

    /** @var array<string, list<PurchaseRequestTemplateLine>> */
    private array $templateLines = [];

    public function __construct(
        private readonly EsbConnectionScope $source,
        private readonly EsbConnectionScope $target,
    ) {
        $this->sourceRequests = $source->make(PurchaseRequestSource::class);
        $this->targetRequests = $target->make(PurchaseRequestSource::class);
    }

    public function sourceName(): string
    {
        return $this->source->name();
    }

    public function targetName(): string
    {
        return $this->target->name();
    }

    /**
     * Forget every remembered match for this pair, so the next lookups read
     * both sides again.
     */
    public function forgetRemembered(): void
    {
        $this->pairQuery()->delete();
    }

    /**
     * The target branch with the same code as the source branch.
     *
     * @param  string|null  $label  How the document names the branch, for
     *                              the reason when the source no longer
     *                              lists it.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function branch(int $sourceBranchId, ?string $label = null): ResolvedReference
    {
        $key = (string) $sourceBranchId;

        if (($remembered = $this->remembered(self::BRANCH, $key)) !== null) {
            return $remembered;
        }

        $sourceBranch = $this->find($this->branchesOf('source'), static fn (Branch $branch): bool => $branch->id === $sourceBranchId);
        $name = $sourceBranch->name ?? $label ?? '#'.$sourceBranchId;

        if ($sourceBranch === null) {
            throw new UnresolvedReference(sprintf(
                'Branch "%s" is not an active branch at %s, so it cannot be matched in %s.',
                $name, $this->sourceName(), $this->targetName(),
            ));
        }

        $code = self::normalise($sourceBranch->code);

        if ($code === '') {
            throw new UnresolvedReference(sprintf(
                'Branch "%s" has no code at %s, so it cannot be matched in %s.',
                $name, $this->sourceName(), $this->targetName(),
            ));
        }

        $matches = array_values(array_filter(
            $this->branchesOf('target'),
            static fn (Branch $branch): bool => self::normalise($branch->code) === $code,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'Branch "%s" (code %s): %s has %s active branch%s with this code.',
                $name, $code, $this->targetName(),
                $matches === [] ? 'no' : (string) count($matches),
                $matches === [] ? '' : 'es',
            ));
        }

        return $this->remember(self::BRANCH, $key, new ResolvedReference($matches[0]->id, $code, $matches[0]->name));
    }

    /**
     * The target branch's request template with the same name as the source
     * one.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function requestTemplate(int $sourceBranchId, int $sourceTemplateId, ResolvedReference $targetBranch): ResolvedReference
    {
        $key = $sourceBranchId.':'.$sourceTemplateId;

        if (($remembered = $this->remembered(self::REQUEST_TEMPLATE, $key)) !== null) {
            return $remembered;
        }

        $sourceTemplate = $this->find(
            $this->templatesOf('source', $sourceBranchId),
            static fn (RequestTemplate $template): bool => $template->id === $sourceTemplateId,
        );

        if ($sourceTemplate === null) {
            throw new UnresolvedReference(sprintf(
                'Request template #%d is no longer active for the branch at %s, so it cannot be matched in %s.',
                $sourceTemplateId, $this->sourceName(), $this->targetName(),
            ));
        }

        $name = self::normalise($sourceTemplate->name);

        $matches = array_values(array_filter(
            $this->templatesOf('target', $targetBranch->targetId),
            static fn (RequestTemplate $template): bool => self::normalise($template->name) === $name,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'Request template "%s": %s has %s active template%s with this name for branch %s.',
                $sourceTemplate->name, $this->targetName(),
                $matches === [] ? 'no' : (string) count($matches),
                $matches === [] ? '' : 's',
                $targetBranch->matchedOn,
            ));
        }

        return $this->remember(
            self::REQUEST_TEMPLATE,
            $key,
            new ResolvedReference($matches[0]->id, $sourceTemplate->name, $matches[0]->name),
        );
    }

    /**
     * @return list<PurchaseRequestTemplateLine>
     *
     * @throws EsbException
     */
    public function sourceTemplateLines(int $branchId, int $templateId): array
    {
        return $this->templateLines['source:'.$branchId.':'.$templateId]
            ??= $this->sourceRequests->listTemplateLines($branchId, $templateId);
    }

    /**
     * @return list<PurchaseRequestTemplateLine>
     *
     * @throws EsbException
     */
    public function targetTemplateLines(int $branchId, int $templateId): array
    {
        return $this->templateLines['target:'.$branchId.':'.$templateId]
            ??= $this->targetRequests->listTemplateLines($branchId, $templateId);
    }

    /**
     * Codes and names compare without case, surrounding spaces or doubled
     * spaces: "snp " and "SNP" are the same branch.
     */
    public static function normalise(?string $value): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', ' ', trim((string) $value)));
    }

    /**
     * @return list<Branch>
     *
     * @throws EsbException
     */
    private function branchesOf(string $side): array
    {
        return $this->branches[$side] ??= ($side === 'source' ? $this->sourceRequests : $this->targetRequests)->listBranches();
    }

    /**
     * @return list<RequestTemplate>
     *
     * @throws EsbException
     */
    private function templatesOf(string $side, int $branchId): array
    {
        return $this->templates[$side.':'.$branchId]
            ??= ($side === 'source' ? $this->sourceRequests : $this->targetRequests)->listRequestTemplates($branchId);
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @param  callable(T): bool  $matches
     * @return T|null
     */
    private function find(array $items, callable $matches): mixed
    {
        foreach ($items as $item) {
            if ($matches($item)) {
                return $item;
            }
        }

        return null;
    }

    private function remembered(string $type, string $key): ?ResolvedReference
    {
        $mapping = $this->pairQuery()
            ->where('reference_type', $type)
            ->where('source_key', $key)
            ->first();

        return $mapping === null ? null : new ResolvedReference($mapping->target_id, $mapping->matched_on, $mapping->target_label);
    }

    private function remember(string $type, string $key, ResolvedReference $reference): ResolvedReference
    {
        SyncReferenceMapping::query()->updateOrCreate(
            [
                'source_connection' => $this->sourceName(),
                'target_connection' => $this->targetName(),
                'reference_type' => $type,
                'source_key' => $key,
            ],
            [
                'matched_on' => $reference->matchedOn,
                'target_id' => $reference->targetId,
                'target_label' => $reference->targetLabel,
            ],
        );

        return $reference;
    }

    /**
     * @return Builder<SyncReferenceMapping>
     */
    private function pairQuery(): Builder
    {
        return SyncReferenceMapping::query()
            ->where('source_connection', $this->sourceName())
            ->where('target_connection', $this->targetName());
    }
}
