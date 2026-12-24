<?php

namespace App\Actions\ClosingRecaps;

use App\Domain\Canonical\MasterMenu;
use App\Domain\Canonical\MasterMenuQuery;
use App\Integrations\Contracts\MasterMenuSource;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\ClosingItemMapping;
use App\Models\ClosingRecapItem;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;

/**
 * Matches the closing items that have no mapping yet to the FnB master menu
 * by code, case and surrounding spaces ignored (ADR-041). A code the ESB has
 * on more than one menu is never guessed at. A closing menu takes the BOM
 * set on its ESB menu (ADR-040); a POS product takes none.
 *
 * It also completes the BOM of closing menus already mapped without one,
 * from the ESB menu they are mapped to (ADR-043). When the FnB row names a
 * BOM without its ID, the ID is found in Core by that name.
 *
 * Applying matches again from a fresh read: what the browser sends is only
 * which items the operator kept, never the menu or BOM they map to.
 */
class AutoMapClosingItems
{
    /**
     * The FnB list has a fixed page size and no search. A master menu beyond
     * this many pages is refused rather than half read, because a half-read
     * list cannot tell a unique code from a duplicate.
     */
    public const MAX_PAGES = 200;

    public function __construct(
        private readonly MasterMenuSource $menus,
        private readonly SaveClosingMapping $save,
        private readonly FindBomByName $boms,
    ) {}

    /**
     * @return array{
     *     menusRead: int,
     *     matched: list<array{source: string, key: string, code: string|null, name: string|null, menu: array{id: int, code: string, name: string}, bom: array{id: int, name: string|null}|null}>,
     *     ambiguous: list<array{source: string, key: string, code: string|null, name: string|null, menus: list<array{id: int, code: string, name: string}>}>,
     *     unmatched: list<array{source: string, key: string, code: string|null, name: string|null}>,
     *     bomFills: list<array{source: string, key: string, code: string|null, name: string|null, menu: array{id: int, code: string, name: string}, bom: array{id: int, name: string|null}}>,
     *     bomNotFound: list<array{source: string, key: string, code: string|null, name: string|null, esbBomName: string}>
     * }
     *
     * @throws EsbException
     */
    public function preview(): array
    {
        [$byCode, $byId, $read] = $this->readMenus();

        $result = ['menusRead' => $read, 'matched' => [], 'ambiguous' => [], 'unmatched' => [], 'bomFills' => [], 'bomNotFound' => []];

        foreach ($this->unmappedItems() as $item) {
            $row = self::itemRow($item);
            $candidates = $row['code'] === null ? [] : ($byCode[self::codeKey($row['code'])] ?? []);

            if ($candidates === []) {
                $result['unmatched'][] = $row;
            } elseif (count($candidates) > 1) {
                $result['ambiguous'][] = [...$row, 'menus' => array_map(self::menuView(...), $candidates)];
            } else {
                $bom = $this->bomFor($row['source'], $candidates[0]);
                $result['matched'][] = [...$row, 'menu' => self::menuView($candidates[0]), 'bom' => $bom];

                if ($bom === null && self::namesUnfoundBom($row['source'], $candidates[0])) {
                    $result['bomNotFound'][] = [...$row, 'esbBomName' => (string) $candidates[0]->bomName];
                }
            }
        }

        foreach ($this->mappedWithoutBom() as $item) {
            $row = self::itemRow($item);
            $menu = $byId[(int) $item->esb_menu_id] ?? null;

            if ($menu === null) {
                continue;
            }

            $bom = $this->bomFor($row['source'], $menu);

            if ($bom !== null) {
                $result['bomFills'][] = [
                    ...$row,
                    // The menu the operator chose, as stored: only the BOM changes.
                    'menu' => ['id' => (int) $item->esb_menu_id, 'code' => (string) $item->esb_menu_code, 'name' => (string) $item->esb_menu_name],
                    'bom' => $bom,
                ];
            } elseif (self::namesUnfoundBom($row['source'], $menu)) {
                $result['bomNotFound'][] = [...$row, 'esbBomName' => (string) $menu->bomName];
            }
        }

        return $result;
    }

    /**
     * @param  list<array{source: string, key: string}>  $chosen
     * @return array{mapped: int, bomsFilled: int, skipped: int}
     *
     * @throws EsbException
     */
    public function apply(array $chosen, ?int $userId): array
    {
        $wanted = [];

        foreach ($chosen as $item) {
            $wanted[$item['source'].'|'.ClosingItemMapping::keyFor($item['source'], $item['key'])] = true;
        }

        $preview = $this->preview();
        $mapped = $this->saveWanted($preview['matched'], $wanted, $userId);
        $filled = $this->saveWanted($preview['bomFills'], $wanted, $userId);

        return ['mapped' => $mapped, 'bomsFilled' => $filled, 'skipped' => count($wanted) - $mapped - $filled];
    }

    /**
     * Saves each match the operator kept; returns how many.
     *
     * @param  list<array{source: string, key: string, menu: array{id: int, code: string, name: string}, bom: array{id: int, name: string|null}|null}>  $matches
     * @param  array<string, true>  $wanted
     */
    private function saveWanted(array $matches, array $wanted, ?int $userId): int
    {
        $saved = 0;

        foreach ($matches as $match) {
            if (! isset($wanted[$match['source'].'|'.$match['key']])) {
                continue;
            }

            $this->save->item($match['source'], $match['key'], [
                'esbMenuId' => $match['menu']['id'],
                'esbMenuCode' => $match['menu']['code'],
                'esbMenuName' => $match['menu']['name'],
                'bomId' => $match['bom']['id'] ?? null,
                'bomName' => $match['bom']['name'] ?? null,
            ], $userId);

            $saved++;
        }

        return $saved;
    }

    /**
     * Every FnB menu with an ID, grouped by code key and keyed by ID.
     *
     * @return array{0: array<string, list<MasterMenu>>, 1: array<int, MasterMenu>, 2: int}
     *
     * @throws EsbException
     */
    private function readMenus(): array
    {
        $byCode = [];
        $byId = [];
        $read = 0;
        $page = 1;

        do {
            $result = $this->menus->listMenus(new MasterMenuQuery(page: $page));

            foreach ($result->menus as $menu) {
                $read++;

                if ($menu->id === null) {
                    continue;
                }

                $byId[$menu->id] = $menu;

                if (trim($menu->code) !== '') {
                    $byCode[self::codeKey($menu->code)][] = $menu;
                }
            }

            $more = $result->pagination?->hasMorePages() ?? false;
            $page++;

            if ($more && $page > self::MAX_PAGES) {
                throw new RuntimeException(sprintf(
                    'The ESB master menu has more than %d pages; auto-map does not read a partial list.',
                    self::MAX_PAGES,
                ));
            }
        } while ($more);

        return [$byCode, $byId, $read];
    }

    /**
     * The key ClosingItemMapping::keyFor() gives a recap item, as on the
     * items page.
     */
    private const ITEM_KEY = "CASE WHEN i.source = 'closing' THEN CAST(i.menu_id AS VARCHAR(50)) ELSE UPPER(i.product_code) END";

    /**
     * The closing items no mapping names, one row per item.
     *
     * @return list<stdClass>
     */
    private function unmappedItems(): array
    {
        $key = self::ITEM_KEY;

        return DB::table('closing_recap_items as i')
            ->leftJoin('closing_item_mappings as m', function ($join) use ($key): void {
                $join->on('m.source', '=', 'i.source')->on('m.item_key', '=', DB::raw($key));
            })
            ->whereNull('m.id')
            ->select([
                'i.source',
                DB::raw("{$key} as item_key"),
                DB::raw('MAX(COALESCE(i.menu_code, i.product_code)) as code'),
                DB::raw('MAX(COALESCE(i.menu_name, i.product_name)) as name'),
            ])
            ->groupBy('i.source', DB::raw($key))
            ->orderBy('i.source')
            ->orderByRaw('MAX(COALESCE(i.menu_name, i.product_name))')
            ->get()
            ->all();
    }

    /**
     * Closing menus mapped to an ESB menu but to no BOM (ADR-043), with the
     * menu they are mapped to.
     *
     * @return list<stdClass>
     */
    private function mappedWithoutBom(): array
    {
        $key = self::ITEM_KEY;

        return DB::table('closing_recap_items as i')
            ->join('closing_item_mappings as m', function ($join) use ($key): void {
                $join->on('m.source', '=', 'i.source')->on('m.item_key', '=', DB::raw($key));
            })
            ->where('i.source', ClosingRecapItem::SOURCE_CLOSING)
            ->whereNotNull('m.esb_menu_id')
            ->whereNull('m.bom_id')
            ->select([
                'i.source',
                DB::raw("{$key} as item_key"),
                DB::raw('MAX(COALESCE(i.menu_code, i.product_code)) as code'),
                DB::raw('MAX(COALESCE(i.menu_name, i.product_name)) as name'),
                DB::raw('MAX(m.esb_menu_id) as esb_menu_id'),
                DB::raw('MAX(m.esb_menu_code) as esb_menu_code'),
                DB::raw('MAX(m.esb_menu_name) as esb_menu_name'),
            ])
            ->groupBy('i.source', DB::raw($key))
            ->orderByRaw('MAX(COALESCE(i.menu_name, i.product_name))')
            ->get()
            ->all();
    }

    /**
     * The BOM a closing menu takes from its ESB menu: the ID the FnB row
     * gives, else the Core BOM with exactly the name it gives (ADR-043).
     *
     * @return array{id: int, name: string|null}|null
     *
     * @throws EsbException
     */
    private function bomFor(string $source, MasterMenu $menu): ?array
    {
        if ($source !== ClosingRecapItem::SOURCE_CLOSING) {
            return null;
        }

        if ($menu->bomId !== null) {
            return ['id' => $menu->bomId, 'name' => $menu->bomName];
        }

        return $menu->bomName === null ? null : $this->boms->find($menu->bomName);
    }

    /**
     * Whether the ESB menu names a BOM that could not be numbered.
     */
    private static function namesUnfoundBom(string $source, MasterMenu $menu): bool
    {
        return $source === ClosingRecapItem::SOURCE_CLOSING && $menu->bomId === null && $menu->bomName !== null;
    }

    /**
     * @return array{source: string, key: string, code: string|null, name: string|null}
     */
    private static function itemRow(stdClass $item): array
    {
        return [
            'source' => (string) $item->source,
            'key' => (string) $item->item_key,
            'code' => $item->code === null ? null : (string) $item->code,
            'name' => $item->name === null ? null : (string) $item->name,
        ];
    }

    /**
     * @return array{id: int, code: string, name: string}
     */
    private static function menuView(MasterMenu $menu): array
    {
        return ['id' => (int) $menu->id, 'code' => $menu->code, 'name' => $menu->name];
    }

    private static function codeKey(string $code): string
    {
        return mb_strtoupper(trim($code));
    }
}
