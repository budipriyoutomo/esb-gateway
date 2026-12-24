<?php

namespace App\Http\Controllers\ClosingRecaps;

use App\Actions\ClosingRecaps\AutoMapClosingItems as AutoMap;
use App\Actions\ClosingRecaps\SaveClosingMapping;
use App\Authorization\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\ClosingRecaps\AutoMapClosingItemsRequest;
use App\Http\Requests\ClosingRecaps\SaveClosingItemMappingRequest;
use App\Http\Requests\ClosingRecaps\SaveClosingOutletMappingRequest;
use App\Http\Requests\ClosingRecaps\SaveClosingPaymentMappingRequest;
use App\Http\Requests\ClosingRecaps\SaveClosingPurposeMappingRequest;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\ClosingItemMapping;
use App\Models\ClosingOutletMapping;
use App\Models\ClosingPaymentMapping;
use App\Models\ClosingPurposeMapping;
use App\Models\ClosingRecap;
use App\Models\ClosingRecapItem;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use stdClass;

/**
 * The closing mappings (ADR-032): outlets, items, purposes and payment
 * methods. Seeing them
 * takes closing-recaps.view (route middleware); changing them takes
 * closing-mappings.manage (the form requests, and here for deletes).
 */
class ClosingMappingController extends Controller
{
    private const ITEMS_PER_PAGE = 50;

    public function __construct(private readonly SaveClosingMapping $save) {}

    // ============================================================ outlets

    public function outlets(Request $request): Response
    {
        $seen = ClosingRecap::query()
            ->select('outlet_code', DB::raw('count(*) as recaps'), DB::raw('max(production_date) as last_date'))
            ->groupBy('outlet_code')
            ->get()
            ->keyBy('outlet_code');

        $mapped = ClosingOutletMapping::query()->get()->keyBy('outlet_code');

        $codes = $seen->keys()->merge($mapped->keys())->unique()->sort()->values();

        return Inertia::render('closing-mappings/outlets', [
            'canManage' => $this->canManage($request),
            'outlets' => $codes->map(fn (string $code): array => [
                'outletCode' => $code,
                'recaps' => (int) ($seen->get($code)?->getAttribute('recaps') ?? 0),
                'lastProductionDate' => self::dateOrNull($seen->get($code)?->getAttribute('last_date')),
                'mapping' => $mapped->get($code)?->toView(),
            ])->all(),
        ]);
    }

    public function updateOutlet(SaveClosingOutletMappingRequest $request, string $outletCode): RedirectResponse
    {
        $this->save->outlet(self::outletCode($outletCode), $request->values(), $request->user()?->id);

        $this->toast('success', 'Outlet mapping saved.');

        return back();
    }

    public function destroyOutlet(Request $request, string $outletCode): RedirectResponse
    {
        $this->authorizeManage($request);
        $code = self::outletCode($outletCode);

        $this->save->delete(
            ClosingOutletMapping::query()->where('outlet_code', $code)->firstOrFail(),
            'outlet',
            $code,
        );

        $this->toast('success', 'Outlet mapping removed.');

        return back();
    }

    // ============================================================== items

    public function items(Request $request): Response
    {
        $validated = $request->validate([
            'source' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', ClosingRecapItem::SOURCES)],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'unmapped' => ['sometimes', 'nullable', 'boolean'],
            'bom' => ['sometimes', 'nullable', 'string', 'in:with,without'],
            'menu' => ['sometimes', 'nullable', 'string', 'in:with,without'],
            'esbMenu' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $filters = array_filter(
            array_map(static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '', $validated),
            static fn (string $value): bool => $value !== '' && $value !== '0',
        );

        // The mapping key (ClosingItemMapping::keyFor): menu_id is stored
        // lower-cased already; a cast, because PostgreSQL's uuid has no LOWER().
        $key = "CASE WHEN i.source = 'closing' THEN CAST(i.menu_id AS VARCHAR(50)) ELSE UPPER(i.product_code) END";

        $rows = DB::table('closing_recap_items as i')
            ->leftJoin('closing_item_mappings as m', function ($join) use ($key): void {
                $join->on('m.source', '=', 'i.source')->on('m.item_key', '=', DB::raw($key));
            })
            ->select([
                'i.source',
                DB::raw("{$key} as item_key"),
                DB::raw('MAX(COALESCE(i.menu_code, i.product_code)) as code'),
                DB::raw('MAX(COALESCE(i.menu_name, i.product_name)) as name'),
                DB::raw('COUNT(DISTINCT i.closing_recap_id) as recaps'),
            ])
            ->when($filters['source'] ?? null, fn ($query, string $source) => $query->where('i.source', $source))
            ->when($filters['search'] ?? null, fn ($query, string $search) => $this->whereAnyLike(
                $query, ['i.menu_code', 'i.menu_name', 'i.product_code', 'i.product_name'], $search,
            ))
            ->when(isset($filters['unmapped']), fn ($query) => $query->whereNull('m.id'))
            // "without" is a closing menu still lacking its BOM: a POS product
            // never takes one, so it is not missing it.
            ->when(($filters['bom'] ?? null) === 'with', fn ($query) => $query->whereNotNull('m.bom_id'))
            ->when(($filters['bom'] ?? null) === 'without', fn ($query) => $query
                ->where('i.source', ClosingRecapItem::SOURCE_CLOSING)
                ->whereNull('m.bom_id'))
            // The ERP menu a sale is booked to: "without" counts every source,
            // a mapping that holds a BOM only included.
            ->when(($filters['menu'] ?? null) === 'with', fn ($query) => $query->whereNotNull('m.esb_menu_id'))
            ->when(($filters['menu'] ?? null) === 'without', fn ($query) => $query->whereNull('m.esb_menu_id'))
            ->when($filters['esbMenu'] ?? null, fn ($query, string $search) => $this->whereAnyLike(
                $query, ['m.esb_menu_code', 'm.esb_menu_name'], $search,
            ))
            ->groupBy('i.source', DB::raw($key))
            ->orderBy('i.source')
            ->orderByRaw('MAX(COALESCE(i.menu_name, i.product_name))')
            ->paginate(self::ITEMS_PER_PAGE)
            ->withQueryString();

        $mappings = ClosingItemMapping::query()
            ->whereIn('item_key', collect($rows->items())->pluck('item_key')->all())
            ->get()
            ->keyBy(fn (ClosingItemMapping $m): string => $m->source.'|'.$m->item_key);

        return Inertia::render('closing-mappings/items', [
            'canManage' => $this->canManage($request),
            'filters' => $filters,
            'items' => $rows->through(fn (stdClass $row): array => [
                'source' => (string) $row->source,
                'key' => (string) $row->item_key,
                'code' => $row->code === null ? null : (string) $row->code,
                'name' => $row->name === null ? null : (string) $row->name,
                'recaps' => (int) $row->recaps,
                'needsBom' => $row->source === ClosingRecapItem::SOURCE_CLOSING,
                'mapping' => $mappings->get($row->source.'|'.$row->item_key)?->toView(),
            ]),
        ]);
    }

    public function updateItem(SaveClosingItemMappingRequest $request, string $source, string $key): RedirectResponse
    {
        $this->save->item($source, self::itemKey($source, $key), $request->values(), $request->user()?->id);

        $this->toast('success', 'Item mapping saved.');

        return back();
    }

    public function destroyItem(Request $request, string $source, string $key): RedirectResponse
    {
        $this->authorizeManage($request);
        $itemKey = self::itemKey($source, $key);

        $this->save->delete(
            ClosingItemMapping::query()->where('source', $source)->where('item_key', $itemKey)->firstOrFail(),
            'item',
            $source.':'.$itemKey,
        );

        $this->toast('success', 'Item mapping removed.');

        return back();
    }

    /**
     * Unmapped items matched to the FnB master menu by code, for the operator
     * to review (ADR-041). An ESB failure is rendered as JSON by
     * EsbExceptionRenderer.
     */
    public function autoMapPreview(AutoMap $autoMap): JsonResponse
    {
        try {
            return response()->json($autoMap->preview());
        } catch (EsbException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function autoMapApply(AutoMapClosingItemsRequest $request, AutoMap $autoMap): RedirectResponse
    {
        try {
            $result = $autoMap->apply($request->items(), $request->user()?->id);
        } catch (EsbException) {
            $this->toast('error', 'The ESB master menu could not be read. Nothing was mapped.');

            return back();
        } catch (RuntimeException $e) {
            $this->toast('error', $e->getMessage());

            return back();
        }

        $this->toast('success', sprintf(
            'Mapped %d %s.%s%s',
            $result['mapped'],
            $result['mapped'] === 1 ? 'item' : 'items',
            $result['bomsFilled'] > 0
                ? sprintf(' Filled %d %s.', $result['bomsFilled'], $result['bomsFilled'] === 1 ? 'BOM' : 'BOMs')
                : '',
            $result['skipped'] > 0
                ? sprintf(' %d skipped: changed meanwhile or no longer a single match.', $result['skipped'])
                : '',
        ));

        return back();
    }

    // =========================================================== purposes

    public function purposes(Request $request): Response
    {
        $mapped = ClosingPurposeMapping::query()->get()->keyBy('kind');

        return Inertia::render('closing-mappings/purposes', [
            'canManage' => $this->canManage($request),
            'purposes' => array_map(fn (string $kind): array => [
                'kind' => $kind,
                'label' => ClosingPurposeMapping::label($kind),
                'mapping' => $mapped->get($kind)?->toView(),
            ], array_keys(ClosingPurposeMapping::KINDS)),
        ]);
    }

    public function updatePurpose(SaveClosingPurposeMappingRequest $request, string $kind): RedirectResponse
    {
        $this->save->purpose($kind, $request->values(), $request->user()?->id);

        $this->toast('success', 'Purpose mapping saved.');

        return back();
    }

    // =========================================================== payments

    /**
     * Payment methods seen in the recaps' sales, and those mapped ahead of
     * any recap. The recaps are few per outlet and day, and only their sales
     * column is read.
     */
    public function payments(Request $request): Response
    {
        /** @var array<string, array{paymentMethod: string, recaps: int}> $seen */
        $seen = [];

        foreach (ClosingRecap::query()->whereNotNull('sales')->select(['id', 'sales'])->lazyById(200) as $recap) {
            $inRecap = [];

            foreach ($recap->sales ?? [] as $sales) {
                foreach ($sales['payments'] ?? [] as $payment) {
                    $method = trim((string) ($payment['paymentMethod'] ?? ''));
                    $key = ClosingPaymentMapping::keyOf($method);

                    if ($method === '' || isset($inRecap[$key])) {
                        continue;
                    }

                    $inRecap[$key] = true;
                    $seen[$key] ??= ['paymentMethod' => $method, 'recaps' => 0];
                    $seen[$key]['recaps']++;
                }
            }
        }

        // ADR-042: per method, its default and its accounts at single outlets.
        $mapped = ClosingPaymentMapping::query()->orderBy('outlet_code')->get()
            ->groupBy(fn (ClosingPaymentMapping $m): string => ClosingPaymentMapping::keyOf($m->payment_method));

        foreach ($mapped as $key => $mappings) {
            $seen[$key] ??= ['paymentMethod' => $mappings->first()->payment_method, 'recaps' => 0];
        }

        ksort($seen);

        return Inertia::render('closing-mappings/payments', [
            'canManage' => $this->canManage($request),
            'payments' => array_values(array_map(function (array $row) use ($mapped): array {
                $mappings = $mapped->get(ClosingPaymentMapping::keyOf($row['paymentMethod'])) ?? collect();

                return [
                    ...$row,
                    'mapping' => $mappings->first(fn (ClosingPaymentMapping $m): bool => $m->isDefault())?->toView(),
                    'outletMappings' => $mappings->reject(fn (ClosingPaymentMapping $m): bool => $m->isDefault())
                        ->map(fn (ClosingPaymentMapping $m): array => $m->toView())
                        ->values()
                        ->all(),
                ];
            }, $seen)),
            'outlets' => $this->knownOutlets(),
        ]);
    }

    public function updatePayment(SaveClosingPaymentMappingRequest $request, string $paymentMethod): RedirectResponse
    {
        $this->save->payment(trim($paymentMethod), $request->outletCode(), $request->values(), $request->user()?->id);

        $this->toast('success', 'Payment mapping saved.');

        return back();
    }

    /**
     * Removes the method's default, or with ?outlet= its account at that
     * outlet only (ADR-042).
     */
    public function destroyPayment(Request $request, string $paymentMethod): RedirectResponse
    {
        $this->authorizeManage($request);
        $outlet = $request->query('outlet');
        $outlet = is_string($outlet) ? $outlet : null;
        $mapping = ClosingPaymentMapping::findFor($paymentMethod, $outlet);
        abort_if($mapping === null, 404);

        $this->save->delete($mapping, 'payment', ClosingPaymentMapping::auditKey($paymentMethod, $outlet));

        $this->toast('success', 'Payment mapping removed.');

        return back();
    }

    // ============================================================ helpers

    /**
     * The outlets a payment account can be set for: those seen in recaps or
     * mapped to a branch, with the branch name when mapped.
     *
     * @return list<array{code: string, name: string|null}>
     */
    private function knownOutlets(): array
    {
        $names = ClosingOutletMapping::query()->pluck('branch_name', 'outlet_code');

        return ClosingRecap::query()->distinct()->pluck('outlet_code')
            ->merge($names->keys())
            ->map(fn (string $code): string => self::outletCode($code))
            ->unique()
            ->sort()
            ->map(fn (string $code): array => ['code' => $code, 'name' => $names->get($code)])
            ->values()
            ->all();
    }

    private function canManage(Request $request): bool
    {
        return $request->user()?->can(Permission::ManageClosingMappings->value) ?? false;
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($this->canManage($request), 403);
    }

    /**
     * Any of the columns contains the text, case ignored; LIKE's wildcards in
     * the text are taken literally.
     *
     * @param  list<string>  $columns
     */
    private function whereAnyLike(Builder $query, array $columns, string $search): Builder
    {
        $like = '%'.mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search)).'%';

        return $query->where(function (Builder $q) use ($columns, $like): void {
            foreach ($columns as $column) {
                $q->orWhereRaw("LOWER({$column}) LIKE ?", [$like]);
            }
        });
    }

    private static function outletCode(string $value): string
    {
        return mb_strtoupper(trim($value));
    }

    /**
     * A closing menu's key is its menuId (a UUID); anything else is a 404.
     */
    private static function itemKey(string $source, string $value): string
    {
        abort_if($source === ClosingRecapItem::SOURCE_CLOSING && ! Str::isUuid($value), 404);

        return ClosingItemMapping::keyFor($source, $value);
    }

    private static function dateOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? substr($value, 0, 10) : null;
    }
}
