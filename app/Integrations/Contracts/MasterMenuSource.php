<?php

namespace App\Integrations\Contracts;

use App\Domain\Canonical\MasterMenu;
use App\Domain\Canonical\MasterMenuDraft;
use App\Domain\Canonical\MasterMenuPage;
use App\Domain\Canonical\MasterMenuQuery;
use App\Integrations\ESB\Exceptions\EsbException;

/**
 * A provider that can be asked for point-of-sale menu master data ([ESB-013])
 * and given new menus ([ESB-077]). Update is not built.
 *
 * App\Integrations\ESB\Clients\MasterMenuClient is the reference implementation;
 * callers depend on this contract (ADR-016, ADR-019).
 */
interface MasterMenuSource extends OutboundAdapter
{
    /**
     * @throws EsbException
     */
    public function listMenus(MasterMenuQuery $query): MasterMenuPage;

    /**
     * The menu with exactly this code, or null when the provider has none.
     *
     * @param  string  $code  A menu code already validated by the caller.
     *
     * @throws EsbException
     */
    public function findMenu(string $code): ?MasterMenu;

    /**
     * Create a menu. A non-idempotent write, made once.
     *
     * @return int|null The new menu's id, or null when the provider gave none.
     *
     * @throws EsbException
     */
    public function createMenu(MasterMenuDraft $draft): ?int;
}
