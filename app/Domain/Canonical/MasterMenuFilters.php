<?php

namespace App\Domain\Canonical;

/**
 * The filters of the OMS menu list (ADR-044). Get Menu filters upstream by
 * code only ([ESB-013]); every other filter here is applied by the gateway
 * to the whole list. Values are already validated; null means "any".
 */
readonly class MasterMenuFilters
{
    public const BOM_WITH = 'with';

    public const BOM_WITHOUT = 'without';

    public const BOM_VALUES = [self::BOM_WITH, self::BOM_WITHOUT];

    /** The labels the ESB sends in flagTax. */
    public const TAX_LABELS = ['No', 'Yes, Tax', 'Yes, VAT'];

    public const TEXT_MAX_LENGTH = 100;

    public function __construct(
        public int $page = 1,
        public ?string $code = null,
        public ?string $name = null,
        public ?string $category = null,
        /** @var self::BOM_*|null */
        public ?string $bom = null,
        public ?string $tax = null,
    ) {}

    /**
     * Whether a filter only the gateway can apply is set. A code alone is
     * still sent to the ESB, which pages the result.
     */
    public function needsFullList(): bool
    {
        return $this->name !== null || $this->category !== null || $this->bom !== null || $this->tax !== null;
    }

    public function toUpstreamQuery(): MasterMenuQuery
    {
        return new MasterMenuQuery(page: $this->page, code: $this->code);
    }

    /**
     * Text filters match anywhere in the field, case ignored. The name filter
     * also reads the short and alternative names.
     */
    public function matches(MasterMenu $menu): bool
    {
        if ($this->code !== null && ! self::contains($menu->code, $this->code)) {
            return false;
        }

        if ($this->name !== null && ! self::nameContains($menu, $this->name)) {
            return false;
        }

        if ($this->category !== null && ! self::contains($menu->categoryName, $this->category)) {
            return false;
        }

        if ($this->bom !== null) {
            $hasBom = $menu->bomId !== null || $menu->bomName !== null;

            if ($hasBom !== ($this->bom === self::BOM_WITH)) {
                return false;
            }
        }

        return $this->tax === null || mb_strtolower((string) $menu->taxLabel) === mb_strtolower($this->tax);
    }

    /**
     * A picker's one search text: in the code or in any of the names.
     */
    public static function codeOrNameContains(MasterMenu $menu, string $search): bool
    {
        return self::contains($menu->code, $search) || self::nameContains($menu, $search);
    }

    private static function nameContains(MasterMenu $menu, string $name): bool
    {
        return self::contains($menu->name, $name)
            || self::contains($menu->shortName, $name)
            || self::contains($menu->alternativeName, $name);
    }

    private static function contains(?string $haystack, string $needle): bool
    {
        return $haystack !== null && str_contains(mb_strtolower($haystack), mb_strtolower($needle));
    }
}
