<?php

namespace App\Actions\PosMasters;

use App\Actions\ClosingRecaps\AutoMapClosingItems;
use App\Actions\Menus\ListOmsMenus;
use App\Domain\Canonical\MasterMenu;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\ClosingItemMapping;
use App\Models\ClosingRecapItem;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The menus and products the POS sent in closing recaps, and whether the
 * ESB has each (ADR-045). They are matched to the OMS menu list by code,
 * case and surrounding spaces ignored, as auto-map does (ADR-041).
 */
class PosMenuItems
{
    /** No ESB menu has the code (or the POS sent none): it can be added. */
    public const STATE_NEW = 'new';

    /** One ESB menu has the code, but the item is not mapped to it yet. */
    public const STATE_IN_ESB = 'in-esb';

    /** Several ESB menus have the code: a person must choose. */
    public const STATE_AMBIGUOUS = 'ambiguous';

    /** Mapped to an ESB menu, whatever its code. */
    public const STATE_MAPPED = 'mapped';

    public const STATES = [self::STATE_NEW, self::STATE_IN_ESB, self::STATE_AMBIGUOUS, self::STATE_MAPPED];

    public function __construct(private readonly ListOmsMenus $menus) {}

    /**
     * Every item, those the ESB lacks first.
     *
     * @return array{
     *     items: list<array{source: string, key: string, code: string|null, name: string|null, recaps: int, state: string, menus: list<array{id: int|null, code: string, name: string}>}>,
     *     menusRead: int,
     *     readAt: string,
     * }
     *
     * @throws EsbException
     */
    public function all(bool $refresh = false): array
    {
        $list = $this->menus->all($refresh);
        $byCode = [];

        foreach ($list['menus'] as $menu) {
            $byCode[self::codeKey($menu->code)][] = $menu;
        }

        $mapped = ClosingItemMapping::query()->whereNotNull('esb_menu_id')->get()
            ->keyBy(fn (ClosingItemMapping $m): string => $m->source.'|'.$m->item_key);

        $items = [];

        foreach ($this->query()->get() as $row) {
            $code = $row->code === null ? '' : self::codeKey((string) $row->code);
            $found = $code === '' ? [] : ($byCode[$code] ?? []);
            $mapping = $mapped->get($row->source.'|'.$row->item_key);

            $items[] = [
                'source' => (string) $row->source,
                'key' => (string) $row->item_key,
                'code' => $row->code === null ? null : (string) $row->code,
                'name' => $row->name === null ? null : (string) $row->name,
                'recaps' => (int) $row->recaps,
                'state' => match (true) {
                    $mapping !== null => self::STATE_MAPPED,
                    $found === [] => self::STATE_NEW,
                    count($found) === 1 => self::STATE_IN_ESB,
                    default => self::STATE_AMBIGUOUS,
                },
                'menus' => $mapping !== null
                    ? [['id' => $mapping->esb_menu_id, 'code' => (string) $mapping->esb_menu_code, 'name' => (string) $mapping->esb_menu_name]]
                    : array_map(static fn (MasterMenu $menu): array => ['id' => $menu->id, 'code' => $menu->code, 'name' => $menu->name], $found),
            ];
        }

        $order = array_flip(self::STATES);
        usort($items, static fn (array $a, array $b): int => [$order[$a['state']], mb_strtoupper((string) $a['name'])]
            <=> [$order[$b['state']], mb_strtoupper((string) $b['name'])]);

        return ['items' => $items, 'menusRead' => count($list['menus']), 'readAt' => $list['readAt']];
    }

    /**
     * One item as the POS names it, with the unit prices of the newest recap
     * that priced it; null when no recap carried it. No ESB call.
     *
     * @return array{source: string, key: string, code: string|null, name: string|null, prices: list<int|float>}|null
     */
    public function find(string $source, string $key): ?array
    {
        $key = ClosingItemMapping::keyFor($source, $key);
        $row = $this->query()
            ->where('i.source', $source)
            ->whereRaw(AutoMapClosingItems::ITEM_KEY.' = ?', [$key])
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'source' => $source,
            'key' => $key,
            'code' => $row->code === null ? null : (string) $row->code,
            'name' => $row->name === null ? null : (string) $row->name,
            'prices' => $this->latestPrices($source, $key),
        ];
    }

    /**
     * @return list<int|float>
     */
    private function latestPrices(string $source, string $key): array
    {
        $item = ClosingRecapItem::query()
            ->from('closing_recap_items as i')
            ->join('closing_recaps as r', 'r.id', '=', 'i.closing_recap_id')
            ->where('i.source', $source)
            ->whereRaw(AutoMapClosingItems::ITEM_KEY.' = ?', [$key])
            ->whereNotNull('i.prices')
            ->orderByDesc('r.production_date')
            ->orderByDesc('i.id')
            ->select('i.*')
            ->first();

        $prices = [];

        foreach ($item->prices ?? [] as $line) {
            $price = $line['originalPrice'] ?? null;

            if (is_numeric($price)) {
                $prices[(string) $price] = $price + 0;
            }
        }

        return array_values($prices);
    }

    private function query(): Builder
    {
        $key = AutoMapClosingItems::ITEM_KEY;

        return DB::table('closing_recap_items as i')
            ->select([
                'i.source',
                DB::raw("{$key} as item_key"),
                DB::raw('MAX(COALESCE(i.menu_code, i.product_code)) as code'),
                DB::raw('MAX(COALESCE(i.menu_name, i.product_name)) as name'),
                DB::raw('COUNT(DISTINCT i.closing_recap_id) as recaps'),
            ])
            ->groupBy('i.source', DB::raw($key));
    }

    public static function codeKey(string $code): string
    {
        return mb_strtoupper(trim($code));
    }
}
