<?php

namespace App\Actions\Menus;

use App\Domain\Canonical\LookupOption;
use App\Domain\Canonical\LookupPage;
use App\Domain\Canonical\MasterMenu;
use App\Domain\Canonical\MasterMenuFilters;
use App\Domain\Canonical\MasterMenuQuery;
use App\Domain\Canonical\Pagination;
use App\Integrations\Contracts\MasterMenuSource;
use App\Integrations\ESB\EsbConnectionResolver;
use App\Integrations\ESB\Exceptions\EsbException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * The OMS menu list (ADR-044). With no filter but the code, the ESB pages it
 * as before. Any other filter needs the whole list: it is read once, kept
 * for CACHE_SECONDS per ESB connection and environment, then filtered and
 * paged here.
 */
class ListOmsMenus
{
    public const PAGE_SIZE = 20;

    public const CACHE_SECONDS = 300;

    /** A list longer than this is refused rather than half read. */
    public const MAX_PAGES = 200;

    public function __construct(
        private readonly MasterMenuSource $menus,
        private readonly EsbConnectionResolver $connections,
        private readonly Cache $cache,
    ) {}

    /**
     * @return array{menus: list<MasterMenu>, pagination: Pagination|null, listInfo: array{menusRead: int, readAt: string}|null}
     *
     * @throws EsbException
     */
    public function handle(MasterMenuFilters $filters, bool $refresh = false): array
    {
        if (! $filters->needsFullList()) {
            $page = $this->menus->listMenus($filters->toUpstreamQuery());

            return ['menus' => $page->menus, 'pagination' => $page->pagination, 'listInfo' => null];
        }

        $list = $this->wholeList($refresh);
        $matching = array_values(array_filter($list['menus'], $filters->matches(...)));
        $lastPage = max(1, (int) ceil(count($matching) / self::PAGE_SIZE));
        $page = min($filters->page, $lastPage);

        return [
            'menus' => array_slice($matching, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE),
            'pagination' => new Pagination(page: $page, limit: self::PAGE_SIZE, count: count($matching)),
            'listInfo' => ['menusRead' => count($list['menus']), 'readAt' => $list['readAt']],
        ];
    }

    /**
     * Menu picker options whose code or name contains the text, from the same
     * whole list: one ESB page alone would miss menus on the others.
     *
     * @throws EsbException
     */
    public function searchOptions(string $search, int $page, int $limit): LookupPage
    {
        $options = [];

        foreach ($this->wholeList()['menus'] as $menu) {
            $option = MasterMenuFilters::codeOrNameContains($menu, $search) ? LookupOption::fromMasterMenu($menu) : null;

            if ($option !== null) {
                $options[] = $option;
            }
        }

        return LookupPage::fromAll($options, null, $page, $limit);
    }

    /**
     * Every menu, from the kept copy or, with $refresh, a new read.
     *
     * @return array{menus: list<MasterMenu>, readAt: string}
     *
     * @throws EsbException
     */
    public function all(bool $refresh = false): array
    {
        return $this->wholeList($refresh);
    }

    /** Drop the kept copy, after a write that may have changed the list. */
    public function forget(): void
    {
        $this->cache->forget($this->cacheKey());
    }

    /**
     * Kept as plain arrays: the cache unserializes no classes.
     *
     * @return array{menus: list<MasterMenu>, readAt: string}
     *
     * @throws EsbException
     */
    private function wholeList(bool $refresh = false): array
    {
        $key = $this->cacheKey();

        if ($refresh) {
            $this->cache->forget($key);
        }

        /** @var array{menus: list<array<string, mixed>>, readAt: string} $kept */
        $kept = $this->cache->remember($key, self::CACHE_SECONDS, fn (): array => [
            'menus' => array_map(static fn (MasterMenu $menu): array => $menu->toArray(), $this->readAll()),
            'readAt' => Carbon::now()->toIso8601String(),
        ]);

        return ['menus' => array_map(MasterMenu::fromArray(...), $kept['menus']), 'readAt' => $kept['readAt']];
    }

    /**
     * @return list<MasterMenu>
     *
     * @throws EsbException
     */
    private function readAll(): array
    {
        $menus = [];
        $page = 1;

        do {
            $result = $this->menus->listMenus(new MasterMenuQuery(page: $page));
            array_push($menus, ...$result->menus);

            $more = $result->pagination?->hasMorePages() ?? false;
            $page++;

            if ($more && $page > self::MAX_PAGES) {
                throw new RuntimeException(sprintf('The ESB master menu has more than %d pages; it is not filtered from a partial list.', self::MAX_PAGES));
            }
        } while ($more);

        return $menus;
    }

    /**
     * Named ESB connections can point at different companies: each keeps
     * its own list. v2: plain arrays; entries before it held objects.
     */
    private function cacheKey(): string
    {
        return sprintf('oms-menus:v2:%s:%s', $this->connections->connection(), $this->connections->configuredEnvironment()->value);
    }
}
