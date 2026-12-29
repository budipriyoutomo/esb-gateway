<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * A point-of-sale menu item with its prices, package groups, and extras.
 *
 * The field set is the ESB OMS Get Menu row's, read-only ([ESB-013]). Flags
 * are nullable because the vendor sends "Yes"/"No" labels or 1/0 and anything
 * else is not guessed at. `taxLabel` stays a label: the ESB returns "No",
 * "Yes, Tax", or "Yes, VAT", and the gateway applies no tax rule of its own.
 */
readonly class MasterMenu implements JsonSerializable
{
    /**
     * @param  list<MasterMenuTemplatePrice>  $templates
     * @param  list<MasterMenuPackageGroup>  $packageGroups
     * @param  list<MasterMenuExtra>  $extras
     * @param  list<string>  $icons
     * @param  list<string>  $tags
     * @param  list<MasterMenuReference>  $relatedMenus
     */
    public function __construct(
        public string $provider,
        public ?int $id,
        public string $code,
        public string $name,
        public ?string $shortName = null,
        public ?string $alternativeName = null,
        public ?string $categoryName = null,
        public ?string $bomName = null,
        public ?bool $active = null,
        public ?string $taxLabel = null,
        public ?bool $otherTax = null,
        public ?bool $openPrice = null,
        public ?bool $printZeroValue = null,
        public ?string $zeroValueText = null,
        public ?string $salesAccount = null,
        public ?string $cogsAccount = null,
        public ?string $discountAccount = null,
        public ?string $description = null,
        public ?string $notes = null,
        public ?string $buttonColor = null,
        public ?bool $separatePrintPackage = null,
        public ?bool $separateTaxCalculation = null,
        public array $templates = [],
        public array $packageGroups = [],
        public array $extras = [],
        public array $icons = [],
        public array $tags = [],
        public array $relatedMenus = [],
        // The ESB sends 0 for a menu without a BOM; that is null here.
        public ?int $bomId = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }

    /**
     * Plain arrays all the way down, for the cache: config/cache.php allows
     * no classes to be unserialized.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $plain = static fn (JsonSerializable $entry): mixed => $entry->jsonSerialize();

        return [
            ...get_object_vars($this),
            'templates' => array_map($plain, $this->templates),
            'packageGroups' => array_map(static fn (MasterMenuPackageGroup $group): array => [
                ...$group->jsonSerialize(),
                'items' => array_map($plain, $group->items),
            ], $this->packageGroups),
            'extras' => array_map($plain, $this->extras),
            'relatedMenus' => array_map($plain, $this->relatedMenus),
        ];
    }

    /**
     * Back from toArray().
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(...[
            ...$data,
            'templates' => array_map(static fn (array $entry) => new MasterMenuTemplatePrice(...$entry), $data['templates']),
            'packageGroups' => array_map(static fn (array $group) => new MasterMenuPackageGroup(...[
                ...$group,
                'items' => array_map(static fn (array $entry) => new MasterMenuPackageItem(...$entry), $group['items']),
            ]), $data['packageGroups']),
            'extras' => array_map(static fn (array $entry) => new MasterMenuExtra(...$entry), $data['extras']),
            'relatedMenus' => array_map(static fn (array $entry) => new MasterMenuReference(...$entry), $data['relatedMenus']),
        ]);
    }
}
