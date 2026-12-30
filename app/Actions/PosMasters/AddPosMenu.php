<?php

namespace App\Actions\PosMasters;

use App\Actions\ClosingRecaps\SaveClosingMapping;
use App\Actions\Menus\ListOmsMenus;
use App\Actions\Support\MasterRecord;
use App\Actions\Support\RecordOperation;
use App\Actions\Support\RecordWrites;
use App\Actions\Support\WriteAlreadyInFlight;
use App\Audit\AuditAction;
use App\Domain\Canonical\MasterMenuDraft;
use App\Integrations\Contracts\MasterMenuSource;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Models\ClosingItemMapping;
use App\Models\ClosingRecapItem;
use Illuminate\Validation\ValidationException;

/**
 * Create a menu the POS sent in the ESB, then map the item to it (ADR-045).
 * The write rules are RecordWrites'. The code is looked up in a fresh ESB
 * list first; the ESB refuses a code it already has as well.
 */
class AddPosMenu
{
    public function __construct(
        private readonly MasterMenuSource $menus,
        private readonly ListOmsMenus $list,
        private readonly RecordWrites $writes,
        private readonly SaveClosingMapping $mappings,
    ) {}

    /**
     * @param  array{source: string, key: string}  $item  As PosMenuItems::find() gives it.
     * @return int|null The new menu's id; null when the ESB gave none, and nothing is mapped.
     *
     * @throws ValidationException when the item is mapped or the code taken
     * @throws WriteAlreadyInFlight when this person's previous create is still running
     * @throws EsbException when an ESB call fails; see mayHaveBeenApplied()
     */
    public function handle(array $item, MasterMenuDraft $draft, ?int $userId): ?int
    {
        $mapping = ClosingItemMapping::query()
            ->where('source', $item['source'])
            ->where('item_key', $item['key'])
            ->first();

        if ($mapping?->esb_menu_id !== null) {
            throw ValidationException::withMessages(['form' => 'This item is already mapped to '.$mapping->menuLabel().'.']);
        }

        foreach ($this->list->all(refresh: true)['menus'] as $menu) {
            if (PosMenuItems::codeKey($menu->code) === PosMenuItems::codeKey($draft->code)) {
                throw ValidationException::withMessages(['code' => sprintf('The ESB already has a menu with this code: %s.', $menu->name)]);
            }
        }

        try {
            $id = $this->writes->create(
                self::record(),
                $this->menus->provider(),
                fn (): ?int => $this->menus->createMenu($draft),
                ['code' => $draft->code, 'name' => $draft->name, 'pos_item' => $item['source'].':'.$item['key']],
            );
        } finally {
            // Whatever happened, the kept list may no longer be the ESB's.
            $this->list->forget();
        }

        if (! is_int($id)) {
            return null;
        }

        // A POS product has no item journal, so its BOM is only on the ESB
        // menu, not in the mapping (ADR-032). A closing menu's BOM
        // mapped earlier stays unless another was chosen.
        $isClosing = $item['source'] === ClosingRecapItem::SOURCE_CLOSING;

        $this->mappings->item($item['source'], $item['key'], [
            'esbMenuId' => $id,
            'esbMenuCode' => $draft->code,
            'esbMenuName' => $draft->name,
            'bomId' => $isClosing ? ($draft->bomId ?? $mapping?->bom_id) : null,
            'bomName' => $isClosing ? ($draft->bomId !== null ? $draft->bomName : $mapping?->bom_name) : null,
        ], $userId);

        return $id;
    }

    private static function record(): MasterRecord
    {
        return new MasterRecord(
            lockPrefix: 'menu',
            audits: [RecordOperation::Create->value => AuditAction::MenuCreated],
            writeUnconfirmed: AuditAction::MenuWriteUnconfirmed,
        );
    }
}
