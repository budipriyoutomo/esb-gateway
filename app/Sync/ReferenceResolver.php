<?php

namespace App\Sync;

use App\Domain\Canonical\Branch;
use App\Domain\Canonical\LookupKind;
use App\Domain\Canonical\LookupOption;
use App\Domain\Canonical\LookupQuery;
use App\Domain\Canonical\PurchaseRequestTemplateLine;
use App\Domain\Canonical\RequestTemplate;
use App\Integrations\Contracts\CoaAccountSource;
use App\Integrations\Contracts\LookupSource;
use App\Integrations\Contracts\PurchaseRequestSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Exceptions\EsbNotFoundException;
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
 * Since Phase 5.1: a currency is matched by its sign and a supplier by its
 * code, both remembered; an account number is the same on both sides, so it is only
 * checked to be an active account on the target, once per run.
 *
 * Built for one validation run. Every list is read at most once per run.
 * Only reads, from both connections.
 */
final class ReferenceResolver
{
    public const BRANCH = 'branch';

    public const REQUEST_TEMPLATE = 'request-template';

    public const CURRENCY = 'currency';

    public const SUPPLIER = 'supplier';

    /**
     * Enough for a whole currency or supplier list in one read: the ESB
     * returns it whole and LookupPage pages it.
     */
    private const WHOLE_LIST_LIMIT = 100000;

    private readonly PurchaseRequestSource $sourceRequests;

    private readonly PurchaseRequestSource $targetRequests;

    /** @var array<string, list<Branch>> */
    private array $branches = [];

    /** @var array<string, list<RequestTemplate>> */
    private array $templates = [];

    /** @var array<string, list<PurchaseRequestTemplateLine>> */
    private array $templateLines = [];

    /**
     * Whole lookup lists, by side and kind.
     *
     * @var array<string, list<LookupOption>>
     */
    private array $options = [];

    /**
     * Target accounts already checked: null when usable, else why not.
     *
     * @var array<string, string|null>
     */
    private array $accounts = [];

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
     * The target currency with the same sign as the source currency.
     *
     * @param  string|null  $label  How the document names the currency.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function currency(int $sourceCurrencyId, ?string $label = null): ResolvedReference
    {
        return $this->listed(self::CURRENCY, LookupKind::Currencies, $sourceCurrencyId, $label, ['Currency', 'currency', 'currencies', 'sign']);
    }

    /**
     * The target supplier with the same code as the source supplier.
     *
     * @param  string|null  $label  How the document names the supplier.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function supplier(int $sourceSupplierId, ?string $label = null): ResolvedReference
    {
        return $this->listed(self::SUPPLIER, LookupKind::Suppliers, $sourceSupplierId, $label, ['Supplier', 'supplier', 'suppliers', 'code']);
    }

    /**
     * Match a reference from a whole lookup list by its code (a currency's
     * sign, a supplier's code), and remember the match.
     *
     * @param  array{0: string, 1: string, 2: string, 3: string}  $words  Noun, singular, plural, what the code is called.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    private function listed(string $type, LookupKind $kind, int $sourceId, ?string $label, array $words): ResolvedReference
    {
        [$noun, $singular, $plural, $codeWord] = $words;
        $key = (string) $sourceId;

        if (($remembered = $this->remembered($type, $key)) !== null) {
            return $remembered;
        }

        $sourceOption = $this->find(
            $this->optionsOf('source', $kind),
            static fn (LookupOption $option): bool => $option->value === $key,
        );
        $name = $sourceOption->label ?? $label ?? '#'.$sourceId;

        if ($sourceOption === null) {
            throw new UnresolvedReference(sprintf(
                '%s "%s" is not an active %s at %s, so it cannot be matched in %s.',
                $noun, $name, $singular, $this->sourceName(), $this->targetName(),
            ));
        }

        $code = self::normalise($sourceOption->code);

        if ($code === '') {
            throw new UnresolvedReference(sprintf(
                '%s "%s" has no %s at %s, so it cannot be matched in %s.',
                $noun, $name, $codeWord, $this->sourceName(), $this->targetName(),
            ));
        }

        $matches = array_values(array_filter(
            $this->optionsOf('target', $kind),
            static fn (LookupOption $option): bool => self::normalise($option->code) === $code,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                '%s "%s" (%s %s): %s has %s active %s with this %s.',
                $noun, $name, $codeWord, $code, $this->targetName(),
                $matches === [] ? 'no' : (string) count($matches),
                count($matches) > 1 ? $plural : $singular,
                $codeWord,
            ));
        }

        return $this->remember($type, $key, new ResolvedReference((int) $matches[0]->value, $code, $matches[0]->label));
    }

    /**
     * Check that the target has this account number, active.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function account(string $coaNo): void
    {
        if (! array_key_exists($coaNo, $this->accounts)) {
            try {
                $account = $this->target->make(CoaAccountSource::class)->findAccount($coaNo);
            } catch (EsbNotFoundException) {
                $account = null;
            }

            $this->accounts[$coaNo] = match (true) {
                $account === null => sprintf('account %s is not in %s.', $coaNo, $this->targetName()),
                $account->active === false => sprintf('account %s is not active in %s.', $coaNo, $this->targetName()),
                default => null,
            };
        }

        if ($this->accounts[$coaNo] !== null) {
            throw new UnresolvedReference($this->accounts[$coaNo]);
        }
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
     * @return list<LookupOption>
     *
     * @throws EsbException
     */
    private function optionsOf(string $side, LookupKind $kind): array
    {
        return $this->options[$side.':'.$kind->value] ??= ($side === 'source' ? $this->source : $this->target)
            ->make(LookupSource::class)
            ->lookup($kind, new LookupQuery(limit: self::WHOLE_LIST_LIMIT))
            ->options;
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
