<?php

namespace App\Http\Requests\ClosingRecaps;

use App\Authorization\Permission;
use App\Models\ClosingRecapItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The items an operator kept from the auto-map preview (ADR-041). Only which
 * items: the menu each maps to is matched again on the server.
 */
class AutoMapClosingItemsRequest extends FormRequest
{
    public const MAX_ITEMS = 2000;

    public function authorize(): bool
    {
        return $this->user()?->can(Permission::ManageClosingMappings->value) ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*' => ['array:source,key'],
            'items.*.source' => ['required', 'string', Rule::in(ClosingRecapItem::SOURCES)],
            'items.*.key' => ['required', 'string', 'max:50'],
        ];
    }

    /**
     * @return list<array{source: string, key: string}>
     */
    public function items(): array
    {
        return array_values(array_map(
            static fn (array $item): array => ['source' => (string) $item['source'], 'key' => (string) $item['key']],
            (array) $this->validated('items'),
        ));
    }
}
