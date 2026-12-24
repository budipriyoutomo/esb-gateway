<?php

namespace App\Actions\Menus;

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

        $key = $this->cacheKey();

        if ($refresh) {
            $this->cache->forget($key);
        }

        /** @var array{menus: list<MasterMenu>, readAt: string} $list */
        $list = $this->cache->remember($key, self::CACHE_SECONDS, fn (): array => [
            'menus' => $this->readAll(),
            'readAt' => Carbon::now()->toIso8601String(),
        ]);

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
     * its own list.
     */
    private function cacheKey(): string
    {
        return sprintf('oms-menus:%s:%s', $this->connections->connection(), $this->connections->configuredEnvironment()->value);
    }
}
