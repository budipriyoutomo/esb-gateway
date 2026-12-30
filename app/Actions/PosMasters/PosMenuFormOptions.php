<?php

namespace App\Actions\PosMasters;

use App\Actions\Menus\ListOmsMenus;
use App\Integrations\Contracts\MenuCategorySource;
use App\Integrations\ESB\Exceptions\EsbException;
use RuntimeException;

/**
 * What the "Add to ESB" form chooses from (ADR-045): the ESB's active menu
 * category details with their category's accounts, and the menu templates.
 */
class PosMenuFormOptions
{
    /** More pages than this are refused rather than half read. */
    public const MAX_CATEGORY_PAGES = 50;

    public function __construct(
        private readonly MenuCategorySource $categories,
        private readonly ListOmsMenus $menus,
    ) {}

    /**
     * @return list<array{detailId: int, label: string, salesAccount: string|null, cogsAccount: string|null, discountAccount: string|null}>
     *
     * @throws EsbException
     */
    public function categories(): array
    {
        $options = [];
        $page = 1;

        do {
            $result = $this->categories->listCategories($page);

            foreach ($result->categories as $category) {
                foreach (self::isActive($category->statusName) ? $category->details : [] as $detail) {
                    if (self::isActive($detail->statusName)) {
                        $options[] = [
                            'detailId' => $detail->id,
                            'label' => $category->name.' › '.$detail->name,
                            'salesAccount' => $category->salesAccount,
                            'cogsAccount' => $category->cogsAccount,
                            'discountAccount' => $category->discountAccount,
                        ];
                    }
                }
            }

            $more = $result->pagination?->hasMorePages() ?? false;
            $page++;

            if ($more && $page > self::MAX_CATEGORY_PAGES) {
                throw new RuntimeException(sprintf('The ESB has more than %d pages of menu categories.', self::MAX_CATEGORY_PAGES));
            }
        } while ($more);

        usort($options, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));

        return $options;
    }

    /**
     * The active templates the ESB's menus are priced on. A template with no
     * menu on it yet is not among them.
     *
     * @return list<array{id: int, name: string}>
     *
     * @throws EsbException
     */
    public function templates(): array
    {
        $templates = [];

        foreach ($this->menus->all()['menus'] as $menu) {
            foreach ($menu->templates as $template) {
                if ($template->active !== false) {
                    $templates[$template->templateId] ??= [
                        'id' => $template->templateId,
                        'name' => $template->templateName ?? 'Template '.$template->templateId,
                    ];
                }
            }
        }

        usort($templates, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $templates;
    }

    private static function isActive(?string $status): bool
    {
        return $status === null || strcasecmp($status, 'Active') === 0;
    }
}
