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
 * Applying matches again from a fresh read: what the browser sends is only
 * which items the operator kept, never the menu they map to.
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
    ) {}

    /**
     * @return array{
     *     menusRead: int,
     *     matched: list<array{source: string, key: string, code: string|null, name: string|null, menu: array{id: int, code: string, name: string}, bom: array{id: int, name: string|null}|null}>,
     *     ambiguous: list<array{source: string, key: string, code: string|null, name: string|null, menus: list<array{id: int, code: string, name: string}>}>,
     *     unmatched: list<array{source: string, key: string, code: string|null, name: string|null}>
     * }
     *
     * @throws EsbException
     */
    public function preview(): array
    {
        [$byCode, $read] = $this->menusByCode();

        $result = ['menusRead' => $read, 'matched' => [], 'ambiguous' => [], 'unmatched' => []];

        foreach ($this->unmappedItems() as $item) {
            $row = [
                'source' => (string) $item->source,
                'key' => (string) $item->item_key,
                'code' => $item->code === null ? null : (string) $item->code,
                'name' => $item->name === null ? null : (string) $item->name,
            ];
            $candidates = $row['code'] === null ? [] : ($byCode[self::codeKey($row['code'])] ?? []);

            if ($candidates === []) {
                $result['unmatched'][] = $row;
            } elseif (count($candidates) > 1) {
                $result['ambiguous'][] = [...$row, 'menus' => array_map(self::menuView(...), $candidates)];
            } else {
                $result['matched'][] = [
                    ...$row,
                    'menu' => self::menuView($candidates[0]),
                    'bom' => $this->bomFor($row['source'], $candidates[0]),
                ];
            }
        }

        return $result;
    }

    /**
     * @param  list<array{source: string, key: string}>  $chosen
     * @return array{mapped: int, skipped: int}
     *
     * @throws EsbException
     */
    public function apply(array $chosen, ?int $userId): array
    {
        $wanted = [];

        foreach ($chosen as $item) {
            $wanted[$item['source'].'|'.ClosingItemMapping::keyFor($item['source'], $item['key'])] = true;
        }

        $mapped = 0;

        foreach ($this->preview()['matched'] as $match) {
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

            $mapped++;
        }

        return ['mapped' => $mapped, 'skipped' => count($wanted) - $mapped];
    }

    /**
     * Every active FnB menu with an ID, grouped by code key.
     *
     * @return array{0: array<string, list<MasterMenu>>, 1: int}
     *
     * @throws EsbException
     */
    private function menusByCode(): array
    {
        $byCode = [];
        $read = 0;
        $page = 1;

        do {
            $result = $this->menus->listMenus(new MasterMenuQuery(page: $page));

            foreach ($result->menus as $menu) {
                $read++;

                if ($menu->id !== null && trim($menu->code) !== '') {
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

        return [$byCode, $read];
    }

    /**
     * The closing items no mapping names, one row per item, as the items page
     * keys them.
     *
     * @return list<stdClass>
     */
    private function unmappedItems(): array
    {
        // ClosingItemMapping::keyFor, as on the items page.
        $key = "CASE WHEN i.source = 'closing' THEN CAST(i.menu_id AS VARCHAR(50)) ELSE UPPER(i.product_code) END";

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
     * @return array{id: int, name: string|null}|null
     */
    private function bomFor(string $source, MasterMenu $menu): ?array
    {
        if ($source !== ClosingRecapItem::SOURCE_CLOSING || $menu->bomId === null) {
            return null;
        }

        return ['id' => $menu->bomId, 'name' => $menu->bomName];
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
