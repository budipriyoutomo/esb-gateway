<?php

namespace App\Sync;

use App\Domain\Canonical\Branch;
use App\Domain\Canonical\BranchQuery;
use App\Domain\Canonical\BranchSummary;
use App\Domain\Canonical\DocumentTemplate;
use App\Domain\Canonical\DocumentTemplateQuery;
use App\Domain\Canonical\LookupKind;
use App\Domain\Canonical\LookupOption;
use App\Domain\Canonical\LookupQuery;
use App\Domain\Canonical\ProductDetailOption;
use App\Domain\Canonical\ProductUnits;
use App\Domain\Canonical\PurchaseRequestTemplateLine;
use App\Domain\Canonical\ReferenceTaxCode;
use App\Domain\Canonical\RequestTemplate;
use App\Domain\Canonical\SupplierCategoryQuery;
use App\Domain\Canonical\SupplierCategorySummary;
use App\Integrations\Contracts\BranchSource;
use App\Integrations\Contracts\CoaAccountSource;
use App\Integrations\Contracts\DocumentTemplateSource;
use App\Integrations\Contracts\LookupSource;
use App\Integrations\Contracts\PurchaseRequestSource;
use App\Integrations\Contracts\SupplierCategorySource;
use App\Integrations\Contracts\UnitOfMeasureSource;
use App\Integrations\ESB\EsbConnectionScope;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Exceptions\EsbNotFoundException;
use App\Models\SyncDocument;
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
 * Since the goods transfer request: a location -- which has no code -- is
 * matched by its name among the matched branch's locations, and remembered;
 * a product by its code and unit, read per run and not remembered (units
 * change); a document this one was raised from by the target number the
 * sync gave it.
 *
 * Since the item journal and the simple transfer: a purpose -- no code
 * either -- by its name, remembered; and, as their lines name a product
 * detail but not its code, the code is read from the source first: from
 * the product when the line names it, else from the source's transfer
 * products for the branch.
 *
 * Since the customer price master sync (ADR-036): a customer by its name and a
 * currency by its name or sign, both read per run and not remembered, as the
 * price names them only that way. Since the customer master sync: a customer
 * category by its name and a sales representative by its code, remembered.
 *
 * Since the supplier master sync: a supplier category by its name (read
 * whole once per run, not remembered), and a product detail's source code
 * from the source's product-detail browse, searched by the product's name.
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

    public const LOCATION = 'location';

    public const PURPOSE = 'purpose';

    public const TAX = 'tax';

    public const CUSTOMER_CATEGORY = 'customer-category';

    public const SALES_REPRESENTATIVE = 'sales-representative';

    /**
     * Enough for a whole currency or supplier list in one read: the ESB
     * returns it whole and LookupPage pages it.
     */
    private const WHOLE_LIST_LIMIT = 100000;

    /** The target's customer list is read in pages of this many, at most MAX_CUSTOMER_PAGES. */
    private const CUSTOMER_PAGE_SIZE = 100;

    private const MAX_CUSTOMER_PAGES = 200;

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

    /**
     * Target products by upper-cased code, read once per run.
     *
     * @var array<string, list<ProductUnits>>
     */
    private array $products = [];

    /** @var list<SupplierCategorySummary>|null the target's supplier categories, read once */
    private ?array $supplierCategories = null;

    /** @var list<ReferenceTaxCode>|null the target's reference tax codes, read once */
    private ?array $referenceTaxes = null;

    /** @var list<BranchSummary>|null every target branch, active or not, read once */
    private ?array $allTargetBranches = null;

    /** @var array<int, string|null> source product codes by product detail id (null: not found) */
    private array $sourceDetailCodes = [];

    /** Pages of the source's product-detail browse read for one name, at most. */
    private const MAX_PRODUCT_DETAIL_PAGES = 10;

    /** The target's supplier categories are read in pages of this many, at most MAX_CATEGORY_PAGES. */
    private const CATEGORY_PAGE_SIZE = 100;

    private const MAX_CATEGORY_PAGES = 50;

    /**
     * Source products by id, read once per run (null: not found).
     *
     * @var array<int, ProductUnits|null>
     */
    private array $sourceProducts = [];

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
     * The target branch a transaction sync would match for this code, with
     * why it would not: the branch master sync's check, which, unlike
     * branch(), says whether the target lacks the code or holds it inactive.
     * Transaction syncs read active branches only, so exactly one active
     * target branch must have the code; inactive ones beside it do not matter.
     *
     * @param  string  $name  How the source names the branch, for the reason.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function targetBranchByCode(string $code, string $name): ResolvedReference
    {
        $wanted = self::normalise($code);
        $activeIds = array_map(static fn (Branch $branch): int => $branch->id, $this->branchesOf('target'));
        $this->allTargetBranches ??= $this->target->make(BranchSource::class)
            ->listBranches(new BranchQuery(limit: self::WHOLE_LIST_LIMIT))
            ->branches;

        $matches = array_values(array_filter(
            $this->allTargetBranches,
            static fn (BranchSummary $branch): bool => self::normalise($branch->code) === $wanted,
        ));
        $active = array_values(array_filter(
            $matches,
            static fn (BranchSummary $branch): bool => in_array($branch->id, $activeIds, true),
        ));

        if (count($active) === 1) {
            return new ResolvedReference($active[0]->id, $wanted, $active[0]->name);
        }

        if ($matches === []) {
            throw new UnresolvedReference(sprintf(
                'Branch "%s" (code %s): %s has no branch with this code. The ESB has no API to create a branch: create it in %s with code %s, then compare again.',
                $name, $wanted, $this->targetName(), $this->targetName(), $wanted,
            ));
        }

        if (count($matches) === 1) {
            throw new UnresolvedReference(sprintf(
                'Branch "%s" (code %s) is inactive in %s (id %d, "%s"). Transaction syncs only match active branches. The ESB has no API to change a branch: activate it in %s, then compare again.',
                $name, $wanted, $this->targetName(), $matches[0]->id, $matches[0]->name, $this->targetName(),
            ));
        }

        throw new UnresolvedReference(sprintf(
            'Branch "%s" (code %s): %s has %d branches with this code: %s. Transaction syncs need exactly one active branch per code.',
            $name, $wanted, $this->targetName(), count($matches),
            implode(', ', array_map(
                static fn (BranchSummary $branch): string => sprintf(
                    '%s (id %d%s)',
                    $branch->name, $branch->id, in_array($branch->id, $activeIds, true) ? '' : ', inactive',
                ),
                $matches,
            )),
        ));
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

        $sourceInactive = false;

        if ($sourceTemplate === null) {
            // No longer active at the source (owner, 2026-12-16): read by id,
            // and matched by name on the target, inactive ones included.
            $inactive = $this->templateById('source', $sourceTemplateId);

            if ($inactive === null || trim($inactive->name) === '') {
                throw new UnresolvedReference(sprintf(
                    'Request template #%d is not found at %s, so it cannot be matched in %s.',
                    $sourceTemplateId, $this->sourceName(), $this->targetName(),
                ));
            }

            $sourceTemplate = new RequestTemplate($inactive->id, $inactive->name);
            $sourceInactive = true;
        }

        $name = self::normalise($sourceTemplate->name);

        $matches = array_values(array_filter(
            $this->templatesOf('target', $targetBranch->targetId),
            static fn (RequestTemplate $template): bool => self::normalise($template->name) === $name,
        ));

        if ($matches === [] && $sourceInactive) {
            $matches = $this->inactiveTargetTemplates($sourceTemplate->name, $targetBranch->targetId);

            if ($matches === []) {
                throw new UnresolvedReference(sprintf(
                    'Request template "%s" (inactive at %s): %s has no template, active or inactive, with this name for branch %s.',
                    $sourceTemplate->name, $this->sourceName(), $this->targetName(), $targetBranch->matchedOn,
                ));
            }
        }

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
     * As supplier(), but a source supplier that is active with no code is
     * matched by name: the one active target supplier with the same name
     * (ignoring case and spacing). For the pricelist master sync only (owner,
     * 2026-12-14, ADR-038): a transaction sync keeps B1, match by code.
     *
     * A name match is never remembered, so it never reaches supplier().
     *
     * @param  string|null  $label  How the document names the supplier.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function supplierByCodeOrName(int $sourceSupplierId, ?string $label = null): ResolvedReference
    {
        $sourceOption = $this->find(
            $this->optionsOf('source', LookupKind::Suppliers),
            static fn (LookupOption $option): bool => $option->value === (string) $sourceSupplierId,
        );

        if ($sourceOption === null || self::normalise($sourceOption->code) !== '') {
            return $this->supplier($sourceSupplierId, $label);
        }

        $name = trim($sourceOption->label) !== '' ? trim($sourceOption->label) : trim($label ?? '');
        $wanted = self::normalise($name);

        if ($wanted === '') {
            return $this->supplier($sourceSupplierId, $label);
        }

        $matches = array_values(array_filter(
            $this->optionsOf('target', LookupKind::Suppliers),
            static fn (LookupOption $option): bool => self::normalise($option->label) === $wanted,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'Supplier "%s" has no code at %s, and %s has %s with this name.%s',
                $name,
                $this->sourceName(),
                $this->targetName(),
                $matches === [] ? 'no active supplier' : count($matches).' active suppliers',
                $matches === [] ? ' Sync the supplier first.' : '',
            ));
        }

        return new ResolvedReference((int) $matches[0]->value, $name, $matches[0]->label);
    }

    /**
     * The target customer category with the same name as the source's.
     * Categories have no code (B1 falls back to the name).
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function customerCategory(int $sourceCategoryId): ResolvedReference
    {
        $key = (string) $sourceCategoryId;

        if (($remembered = $this->remembered(self::CUSTOMER_CATEGORY, $key)) !== null) {
            return $remembered;
        }

        $sourceCategory = $this->find(
            $this->optionsOf('source', LookupKind::CustomerCategories),
            static fn (LookupOption $option): bool => $option->value === $key,
        );

        if ($sourceCategory === null) {
            throw new UnresolvedReference(sprintf(
                'Customer category #%d is not an active customer category at %s, so it cannot be matched in %s.',
                $sourceCategoryId, $this->sourceName(), $this->targetName(),
            ));
        }

        $wanted = self::normalise($sourceCategory->label);
        $matches = array_values(array_filter(
            $this->optionsOf('target', LookupKind::CustomerCategories),
            static fn (LookupOption $option): bool => self::normalise($option->label) === $wanted,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'Customer category "%s": %s has %s with this name.',
                $sourceCategory->label,
                $this->targetName(),
                $matches === [] ? 'no active customer category' : count($matches).' active customer categories',
            ));
        }

        return $this->remember(self::CUSTOMER_CATEGORY, $key, new ResolvedReference((int) $matches[0]->value, $sourceCategory->label, $matches[0]->label));
    }

    /**
     * The target's active supplier category with this name (ignoring case
     * and spacing). Categories have no code. Not remembered: a name is no
     * stable key.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function supplierCategoryNamed(string $name): ResolvedReference
    {
        if ($this->supplierCategories === null) {
            $categories = $this->target->make(SupplierCategorySource::class);
            $this->supplierCategories = [];
            $page = 1;

            do {
                $result = $categories->listCategories(new SupplierCategoryQuery(page: $page, limit: self::CATEGORY_PAGE_SIZE));
                array_push($this->supplierCategories, ...$result->categories);
                $page++;
            } while (($result->pagination?->hasMorePages() ?? false) && $result->categories !== [] && $page <= self::MAX_CATEGORY_PAGES);
        }

        $wanted = self::normalise($name);
        $matches = array_values(array_filter(
            $this->supplierCategories,
            static fn (SupplierCategorySummary $category): bool => $category->id !== null
                && $category->active !== false
                && self::normalise($category->name) === $wanted,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'Supplier category "%s": %s has %s with this name.%s',
                trim($name),
                $this->targetName(),
                $matches === [] ? 'no active supplier category' : count($matches).' active supplier categories',
                $matches === [] ? ' Sync the supplier category first.' : '',
            ));
        }

        return new ResolvedReference((int) $matches[0]->id, trim($name), $matches[0]->name);
    }

    /**
     * The target metric (weight, volume, quantity...) with the same name as
     * the source metric. Metrics have no code. Not remembered: read whole once
     * per run, and a name is no stable key.
     *
     * @param  string|null  $label  How the record names the metric.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function metric(int $sourceMetricId, ?string $label = null): ResolvedReference
    {
        $sourceMetric = $this->find(
            $this->optionsOf('source', LookupKind::Metrics),
            static fn (LookupOption $option): bool => $option->value === (string) $sourceMetricId,
        );
        $name = trim($sourceMetric->label ?? $label ?? '');

        if ($name === '') {
            throw new UnresolvedReference(sprintf(
                'Metric #%d is not a metric at %s, so it cannot be matched in %s.',
                $sourceMetricId, $this->sourceName(), $this->targetName(),
            ));
        }

        $wanted = self::normalise($name);
        $matches = array_values(array_filter(
            $this->optionsOf('target', LookupKind::Metrics),
            static fn (LookupOption $option): bool => self::normalise($option->label) === $wanted,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'Metric "%s": %s has %s with this name.',
                $name, $this->targetName(),
                $matches === [] ? 'no metric' : count($matches).' metrics',
            ));
        }

        return new ResolvedReference((int) $matches[0]->value, $name, $matches[0]->label);
    }

    /**
     * The target's reference tax code (a unit's refTaxID) with this code,
     * ignoring case. Not a tax rate: the tax authority's unit code.
     *
     * @param  string|null  $name  How the record names it, for the reason.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function referenceTaxCode(string $code, ?string $name = null): ResolvedReference
    {
        $this->referenceTaxes ??= $this->target->make(UnitOfMeasureSource::class)->listReferenceTaxes();

        $wanted = self::normalise($code);
        $matches = array_values(array_filter(
            $this->referenceTaxes,
            static fn (ReferenceTaxCode $candidate): bool => self::normalise($candidate->code) === $wanted,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'Reference tax code "%s"%s: %s has %s reference tax code%s %s.',
                trim($code),
                $name === null || trim($name) === '' ? '' : ' ('.trim($name).')',
                $this->targetName(),
                $matches === [] ? 'no' : (string) count($matches),
                count($matches) > 1 ? 's' : '',
                $wanted,
            ));
        }

        return new ResolvedReference($matches[0]->id, trim($code), $matches[0]->name);
    }

    /**
     * The source's product code for a product detail named only by its id
     * and product name (a supplier's product codes): the source's
     * product-detail browse, searched by that name.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function sourceProductDetailCode(int $productDetailId, ?string $productName): string
    {
        if (! array_key_exists($productDetailId, $this->sourceDetailCodes)) {
            $lookup = $this->source->make(LookupSource::class);
            $code = null;
            $page = 1;
            $search = trim((string) $productName);

            do {
                $result = $lookup->lookup(LookupKind::ProductDetails, new LookupQuery(search: $search === '' ? null : $search, page: $page, limit: 100));
                $option = $this->find($result->options, static fn (LookupOption $option): bool => $option->value === (string) $productDetailId);
                $code = $option?->code;
                $page++;
            } while ($code === null && $result->hasMore && $page <= self::MAX_PRODUCT_DETAIL_PAGES);

            $this->sourceDetailCodes[$productDetailId] = $code !== null && trim($code) !== '' ? trim($code) : null;
        }

        return $this->sourceDetailCodes[$productDetailId] ?? throw new UnresolvedReference(sprintf(
            'product detail #%d (%s) cannot be found at %s, so its code is not known.',
            $productDetailId,
            trim((string) $productName),
            $this->sourceName(),
        ));
    }

    /**
     * The target sales representative with the same code as the source's.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function salesRepresentative(int $sourceSalesRepId): ResolvedReference
    {
        return $this->listed(self::SALES_REPRESENTATIVE, LookupKind::SalesRepresentatives, $sourceSalesRepId, null, ['Sales representative', 'sales representative', 'sales representatives', 'code']);
    }

    /**
     * The target's active customer with this name (ignoring case and
     * spacing). A customer price names its customer only by name, on both
     * sides (ADR-036). Not remembered: a name is no stable key.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function customerNamed(string $name): ResolvedReference
    {
        $wanted = self::normalise($name);
        $matches = array_values(array_filter(
            $this->wholeTargetCustomers(),
            static fn (LookupOption $option): bool => self::normalise($option->label) === $wanted,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'Customer "%s": %s has %s with this name.%s',
                trim($name),
                $this->targetName(),
                $matches === [] ? 'no active customer' : count($matches).' active customers',
                $matches === [] ? ' Sync the customer first.' : '',
            ));
        }

        return new ResolvedReference((int) $matches[0]->value, trim($name), $matches[0]->label);
    }

    /**
     * The target's active currency whose name or sign is this one (ignoring
     * case and spacing). A customer price names its currency by one of them.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function currencyNamed(string $name): ResolvedReference
    {
        $wanted = self::normalise($name);
        $matches = array_values(array_filter(
            $this->optionsOf('target', LookupKind::Currencies),
            static fn (LookupOption $option): bool => self::normalise($option->label) === $wanted || self::normalise($option->code) === $wanted,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'Currency "%s": %s has %s with this name or sign.',
                trim($name),
                $this->targetName(),
                $matches === [] ? 'no active currency' : count($matches).' active currencies',
            ));
        }

        return new ResolvedReference((int) $matches[0]->value, trim($name), $matches[0]->label);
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
     * The target location with the same name as the source location, among
     * the target branch's own locations. Locations have no code (B1 falls
     * back to the name, as for request templates).
     *
     * @param  string|null  $label  How the document names the location.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function location(int $sourceLocationId, ?string $label, ResolvedReference $targetBranch): ResolvedReference
    {
        $key = (string) $sourceLocationId;

        if (($remembered = $this->remembered(self::LOCATION, $key)) !== null) {
            return $remembered;
        }

        $sourceLocation = $this->find(
            $this->optionsOf('source', LookupKind::Locations),
            static fn (LookupOption $option): bool => $option->value === $key,
        );
        $name = $sourceLocation->label ?? $label ?? '#'.$sourceLocationId;

        if ($sourceLocation === null) {
            throw new UnresolvedReference(sprintf(
                'Location "%s" is not an active location at %s, so it cannot be matched in %s.',
                $name, $this->sourceName(), $this->targetName(),
            ));
        }

        $wanted = self::normalise($sourceLocation->label);

        $matches = array_values(array_filter(
            $this->optionsOf('target', LookupKind::Locations),
            static fn (LookupOption $option): bool => ($option->meta['branchId'] ?? null) === $targetBranch->targetId
                && self::normalise($option->label) === $wanted,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'Location "%s": %s has %s active location%s with this name for branch %s.',
                $sourceLocation->label, $this->targetName(),
                $matches === [] ? 'no' : (string) count($matches),
                count($matches) > 1 ? 's' : '',
                $targetBranch->matchedOn,
            ));
        }

        return $this->remember(self::LOCATION, $key, new ResolvedReference((int) $matches[0]->value, $sourceLocation->label, $matches[0]->label));
    }

    /**
     * The target's product detail -- the product in one unit -- with this
     * product code (exactly, ignoring case) and unit (ignoring case and
     * spacing). Nothing looser: a near miss is reported, not guessed.
     *
     * An active unit is matched first; only when none has the name is an
     * inactive one taken. A unit inactive in both companies is still on open
     * requests and orders (production, 2026-12-16); the ERP decides whether it
     * takes it on a new document.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function productDetail(string $code, string $unit): ResolvedReference
    {
        $key = mb_strtoupper(trim($code));
        $products = $this->products[$key] ??= $this->target->make(DocumentTemplateSource::class)->findProductsByCode(trim($code));

        if ($products === []) {
            throw new UnresolvedReference(sprintf('product %s is not in %s.', $code, $this->targetName()));
        }

        $active = array_values(array_filter($products, static fn (ProductUnits $product): bool => $product->active !== false));

        if ($active === []) {
            throw new UnresolvedReference(sprintf('product %s is inactive in %s.', $code, $this->targetName()));
        }

        $units = array_merge(...array_map(static fn (ProductUnits $product): array => $product->units, $active));
        $inactiveUnits = array_merge(...array_map(static fn (ProductUnits $product): array => $product->inactiveUnits, $active));
        $sameUnit = static fn (?string $unit): string => mb_strtolower((string) preg_replace('/\s+/u', '', (string) $unit));
        $named = static fn (array $options): array => array_values(array_filter(
            $options,
            static fn (ProductDetailOption $option): bool => $sameUnit($option->uomName) === $sameUnit($unit),
        ));

        $matches = $named($units);

        if ($matches === []) {
            $matches = $named($inactiveUnits);
        }

        if (count($matches) !== 1) {
            $names = static fn (array $options): array => array_values(array_unique(array_filter(array_map(
                static fn (ProductDetailOption $option): ?string => $option->uomName,
                $options,
            ))));
            $inactiveNames = $names($inactiveUnits);

            throw new UnresolvedReference($matches === []
                ? sprintf(
                    'product %s has no unit "%s" in %s (it has: %s%s).',
                    $code, $unit, $this->targetName(),
                    $names($units) === [] ? 'none' : implode(', ', $names($units)),
                    $inactiveNames === [] ? '' : '; inactive: '.implode(', ', $inactiveNames),
                )
                : sprintf('product %s has %d units "%s" in %s.', $code, count($matches), $unit, $this->targetName()));
        }

        return new ResolvedReference($matches[0]->productDetailId, $code.' '.$unit, $matches[0]->productName);
    }

    /**
     * The target product a product detail productDetail() matched belongs
     * to: a goods receipt line names both.
     *
     * @throws UnresolvedReference when productDetail() did not match it
     */
    public function targetProductOf(string $code, int $targetProductDetailId): int
    {
        foreach ($this->products[mb_strtoupper(trim($code))] ?? [] as $product) {
            foreach ([...$product->units, ...$product->inactiveUnits] as $unit) {
                if ($unit->productDetailId === $targetProductDetailId) {
                    return $product->productId;
                }
            }
        }

        throw new UnresolvedReference(sprintf('product %s: its product in %s is not known.', $code, $this->targetName()));
    }

    /**
     * The target purpose with the same name as the source purpose. Purposes
     * have no code (B1 falls back to the name).
     *
     * @param  string|null  $label  How the document names the purpose, used
     *                              when the source no longer lists it.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function purpose(int $sourcePurposeId, ?string $label = null): ResolvedReference
    {
        $key = (string) $sourcePurposeId;

        if (($remembered = $this->remembered(self::PURPOSE, $key)) !== null) {
            return $remembered;
        }

        $sourcePurpose = $this->find(
            $this->optionsOf('source', LookupKind::Purposes),
            static fn (LookupOption $option): bool => $option->value === $key,
        );
        $name = $sourcePurpose->label ?? $label;

        if ($name === null || trim($name) === '') {
            throw new UnresolvedReference(sprintf(
                'purpose #%d is not an active purpose at %s, so it cannot be matched in %s.',
                $sourcePurposeId, $this->sourceName(), $this->targetName(),
            ));
        }

        $wanted = self::normalise($name);

        $matches = array_values(array_filter(
            $this->optionsOf('target', LookupKind::Purposes),
            static fn (LookupOption $option): bool => self::normalise($option->label) === $wanted,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'purpose "%s": %s has %s active purpose%s with this name.',
                trim($name), $this->targetName(),
                $matches === [] ? 'no' : (string) count($matches),
                count($matches) > 1 ? 's' : '',
            ));
        }

        return $this->remember(self::PURPOSE, $key, new ResolvedReference((int) $matches[0]->value, trim($name), $matches[0]->label));
    }

    /**
     * The target tax with the same name and the same rate as the source tax.
     * Taxes have no code (B1 falls back to the name), and a name alone could
     * pair taxes of different rates, so the rate must match too.
     *
     * @param  string|null  $label  How the document names the tax.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function tax(int $sourceTaxId, ?string $label = null): ResolvedReference
    {
        $key = (string) $sourceTaxId;

        if (($remembered = $this->remembered(self::TAX, $key)) !== null) {
            return $remembered;
        }

        $sourceTax = $this->find(
            $this->optionsOf('source', LookupKind::Taxes),
            static fn (LookupOption $option): bool => $option->value === $key,
        );
        $rate = $sourceTax?->meta['rate'] ?? null;

        if ($sourceTax === null || ! is_numeric($rate)) {
            throw new UnresolvedReference(sprintf(
                'Tax "%s" is not an active tax at %s, so it cannot be matched in %s.',
                $sourceTax->label ?? $label ?? '#'.$sourceTaxId, $this->sourceName(), $this->targetName(),
            ));
        }

        $wanted = self::normalise($sourceTax->label);

        $matches = array_values(array_filter(
            $this->optionsOf('target', LookupKind::Taxes),
            static fn (LookupOption $option): bool => self::normalise($option->label) === $wanted
                && is_numeric($option->meta['rate'] ?? null)
                && abs((float) $option->meta['rate'] - (float) $rate) < 0.00005,
        ));

        if (count($matches) !== 1) {
            throw new UnresolvedReference(sprintf(
                'Tax "%s" (%s%%): %s has %s active tax%s with this name and rate.',
                $sourceTax->label, $rate + 0, $this->targetName(),
                $matches === [] ? 'no' : (string) count($matches),
                count($matches) > 1 ? 'es' : '',
            ));
        }

        return $this->remember(self::TAX, $key, new ResolvedReference((int) $matches[0]->value, $sourceTax->label, $matches[0]->label));
    }

    /**
     * The source's code for a product detail a document names without one:
     * from the product when its id is known, else from the source's transfer
     * products for the branch.
     *
     * @param  string|null  $label  How the document names the product.
     *
     * @throws UnresolvedReference
     * @throws EsbException
     */
    public function sourceProductCode(int $productDetailId, ?int $productId, ?int $sourceBranchId, ?string $label = null): string
    {
        $code = null;

        if ($productId !== null) {
            $product = array_key_exists($productId, $this->sourceProducts)
                ? $this->sourceProducts[$productId]
                : ($this->sourceProducts[$productId] = $this->source->make(DocumentTemplateSource::class)->findProduct($productId));

            $code = $product?->productCode;
        } elseif ($sourceBranchId !== null) {
            $option = $this->find(
                $this->transferProductsOf($sourceBranchId),
                static fn (LookupOption $option): bool => $option->value === (string) $productDetailId,
            );

            $code = $option?->code;
        }

        if ($code === null || trim($code) === '') {
            throw new UnresolvedReference(sprintf(
                'product detail #%d%s cannot be found at %s, so its code is not known.',
                $productDetailId, $label === null ? '' : ' ('.$label.')', $this->sourceName(),
            ));
        }

        return trim($code);
    }

    /**
     * The target number of a document this sync already sent for the same
     * connection pair: what a document raised from it must point at.
     *
     * @throws UnresolvedReference when it has not been sent (or its send is
     *                             not settled)
     */
    public function sentDocument(SyncDocumentType $type, string $sourceNumber): string
    {
        $sent = SyncDocument::query()
            ->where('document_type', $type)
            ->where('source_connection', $this->sourceName())
            ->where('target_connection', $this->targetName())
            ->where('source_number', $sourceNumber)
            ->whereIn('status', [SyncDocumentStatus::Synced, SyncDocumentStatus::Approved, SyncDocumentStatus::ChangedAtSource])
            ->whereNotNull('target_number')
            ->value('target_number');

        if (! is_string($sent) || $sent === '') {
            throw new UnresolvedReference(sprintf(
                '%s %s has not been sent to %s yet: send it first, then validate again.',
                $type->label(), $sourceNumber, $this->targetName(),
            ));
        }

        return $sent;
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
     * Every active target customer, read page by page once: the customer
     * list is paged by the ESB, and a run may need any of them.
     *
     * @return list<LookupOption>
     *
     * @throws EsbException
     */
    private function wholeTargetCustomers(): array
    {
        $cacheKey = 'target:'.LookupKind::Customers->value.':whole';

        if (isset($this->options[$cacheKey])) {
            return $this->options[$cacheKey];
        }

        $lookups = $this->target->make(LookupSource::class);
        $options = [];
        $page = 1;

        do {
            $result = $lookups->lookup(LookupKind::Customers, new LookupQuery(page: $page, limit: self::CUSTOMER_PAGE_SIZE));
            array_push($options, ...$result->options);
            $page++;
        } while ($result->hasMore && $result->options !== [] && $page <= self::MAX_CUSTOMER_PAGES);

        return $this->options[$cacheKey] = $options;
    }

    /**
     * The source's transfer products for one branch, read whole once.
     *
     * @return list<LookupOption>
     *
     * @throws EsbException
     */
    private function transferProductsOf(int $sourceBranchId): array
    {
        return $this->options['source:'.LookupKind::TransferProducts->value.':'.$sourceBranchId]
            ??= $this->source->make(LookupSource::class)
                ->lookup(LookupKind::TransferProducts, new LookupQuery(branchId: $sourceBranchId, limit: self::WHOLE_LIST_LIMIT))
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
     * A template by its id, active or not; null when the side has none.
     *
     * @throws EsbException
     */
    private function templateById(string $side, int $id): ?DocumentTemplate
    {
        try {
            return ($side === 'source' ? $this->source : $this->target)->make(DocumentTemplateSource::class)->findDocumentTemplate($id);
        } catch (EsbNotFoundException) {
            return null;
        }
    }

    /**
     * The target's inactive templates with this name (ignoring case and
     * spacing) on the target branch. The list does not say a template's
     * branches, so each candidate is read by its id.
     *
     * @return list<RequestTemplate>
     *
     * @throws EsbException
     */
    private function inactiveTargetTemplates(string $name, int $targetBranchId): array
    {
        $wanted = self::normalise($name);
        $page = $this->target->make(DocumentTemplateSource::class)->listDocumentTemplates(new DocumentTemplateQuery(
            limit: DocumentTemplateQuery::MAX_LIMIT,
            name: trim($name),
            activeOnly: false,
        ));

        $matches = [];

        foreach ($page->templates as $summary) {
            if ($summary->id === null || self::normalise($summary->name) !== $wanted) {
                continue;
            }

            $template = $this->templateById('target', $summary->id);

            if ($template !== null && in_array($targetBranchId, $template->branchIds, true)) {
                $matches[] = new RequestTemplate($template->id, $template->name);
            }
        }

        return $matches;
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
