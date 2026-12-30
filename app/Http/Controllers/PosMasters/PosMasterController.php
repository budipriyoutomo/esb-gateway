<?php

namespace App\Http\Controllers\PosMasters;

use App\Actions\PosMasters\AddPosMenu;
use App\Actions\PosMasters\PosMenuFormOptions;
use App\Actions\PosMasters\PosMenuItems;
use App\Authorization\Permission;
use App\Http\Controllers\Concerns\HandlesRecordForms;
use App\Http\Controllers\Controller;
use App\Http\Requests\PosMasters\ListPosMastersRequest;
use App\Http\Requests\PosMasters\StorePosMenuRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Master data the POS sent, added to the ESB (ADR-045). Menus only: the ESB
 * documents no create for payment methods or branches. Authorization is on
 * the routes and form requests; the write outcomes are HandlesRecordForms'.
 */
class PosMasterController extends Controller
{
    use HandlesRecordForms;

    private const PER_PAGE = 50;

    /** Vendor field => form field, for the ERP's EC0110 errors (ADR-021). */
    private const FIELD_MAP = [
        'menuCategoryDetailID' => 'categoryDetailId',
        'bomID' => 'bomId',
        'menuCode' => 'code',
        'menuName' => 'name',
        'menuShortName' => 'shortName',
        'flagTax' => 'tax',
        'flagOtherTax' => 'otherTax',
        'salesAccount' => 'salesAccount',
        'cogsAccount' => 'cogsAccount',
        'discountAccount' => 'discountAccount',
        'menuTemplates' => 'templates',
    ];

    public function index(ListPosMastersRequest $request, PosMenuItems $items): Response
    {
        $list = $items->all($request->boolean('refresh'));
        $filters = $request->filters();
        $counts = array_fill_keys(PosMenuItems::STATES, 0);

        foreach ($list['items'] as $item) {
            $counts[$item['state']]++;
        }

        $matching = array_values(array_filter($list['items'], static fn (array $item): bool => (! isset($filters['state']) || $item['state'] === $filters['state'])
            && (! isset($filters['search']) || mb_stripos($item['code'].' '.$item['name'], $filters['search']) !== false)));

        $page = min($request->pageNumber(), max(1, (int) ceil(count($matching) / self::PER_PAGE)));

        return Inertia::render('pos-masters/index', [
            'canAdd' => $request->user()?->can(Permission::ManageMenus->value) === true
                && $request->user()->can(Permission::ManageClosingMappings->value),
            'filters' => $filters,
            'counts' => $counts,
            'listInfo' => ['menusRead' => $list['menusRead'], 'readAt' => $list['readAt']],
            'items' => new LengthAwarePaginator(
                array_slice($matching, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
                count($matching),
                self::PER_PAGE,
                $page,
                ['path' => route('pos-masters.index'), 'query' => $filters],
            ),
        ]);
    }

    public function create(string $source, string $key, PosMenuItems $items, PosMenuFormOptions $options): Response
    {
        $item = $items->find($source, $key);
        abort_if($item === null, 404);

        return Inertia::render('pos-masters/form', [
            'item' => $item,
            'categories' => $options->categories(),
            'templates' => $options->templates(),
        ]);
    }

    public function store(StorePosMenuRequest $request, string $source, string $key, PosMenuItems $items, AddPosMenu $add): RedirectResponse
    {
        $item = $items->find($source, $key);
        abort_if($item === null, 404);

        $draft = $request->toDraft();
        $withoutId = false;

        $response = $this->recordSaveOutcome(
            'Menu',
            $draft->name,
            'pos-masters',
            null,
            // Nothing returned: the landing page is the list, not a record.
            function () use ($add, $item, $draft, $request, &$withoutId): void {
                $withoutId = $add->handle($item, $draft, $request->user()?->id) === null;
            },
            self::FIELD_MAP,
        );

        if ($withoutId) {
            $this->toast('warning', sprintf('Menu %s was created, but the ERP gave no ID for it, so it is not mapped yet. Use auto-map on the closing mappings.', $draft->name));
        }

        return $response;
    }
}
