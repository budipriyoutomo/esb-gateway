<?php

namespace App\Http\Requests\Production;

use App\Authorization\Permission;
use App\Domain\Canonical\SimpleManufacturingCosting;
use App\Domain\Canonical\SimpleManufacturingDraft;
use App\Domain\Canonical\SimpleManufacturingDraftItem;
use App\Domain\Canonical\SimpleManufacturingType;
use App\Http\Requests\BaseFormRequest;
use Illuminate\Validation\Rule;

/**
 * A simple manufacturing entry to create or replace ([ESB-056]), checked
 * against the vendor's schema of the chosen variant before anything reaches
 * the ESB:
 *
 * - costing (standard | actual) and type (1 assembly | 2 disassembly);
 * - branch, origin and destination locations, date, BOM, qty > 0, notes up
 *   to 1000;
 * - `outputs`: an assembly makes exactly one product, a disassembly at least
 *   one result; product details unique; an actual assembly needs the result
 *   qty (> 0), an actual disassembly a weight factor (> 0) and optionally a
 *   total qty (>= 0);
 * - `materials`: an actual assembly only, at least one, product details
 *   unique, total qty >= 0 when given. Other variants ignore them.
 *
 * Whether the BOM, the stock and the locations fit is the ERP's to judge.
 * The gateway bounds the number of rows (the vendor documents none).
 */
class SaveSimpleManufacturingRequest extends BaseFormRequest
{
    public const MAX_ROWS = 200;

    public const NOTES_MAX = 1000;

    /** A bound on quantities; the vendor documents none. */
    private const QTY_MAX = 999999999999;

    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::InvokeEsbOperations, Permission::ManageSimpleManufacturing);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $actual = $this->input('costing') === SimpleManufacturingCosting::Actual->value;
        $type = SimpleManufacturingType::tryFrom(is_numeric($this->input('type')) ? (int) $this->input('type') : 0);
        $assembly = $type === SimpleManufacturingType::Assembly;
        $quantity = ['numeric', 'max:'.self::QTY_MAX, 'decimal:0,4'];

        return [
            'costing' => ['required', 'string', Rule::enum(SimpleManufacturingCosting::class)],
            'type' => ['required', 'integer', Rule::enum(SimpleManufacturingType::class)],
            'branchId' => ['required', 'integer', 'min:1'],
            'originLocationId' => ['required', 'integer', 'min:1'],
            'destinationLocationId' => ['required', 'integer', 'min:1'],
            'date' => ['required', 'date_format:Y-m-d'],
            'bomId' => ['required', 'integer', 'min:1'],
            'qty' => ['required', 'gt:0', ...$quantity],
            'notes' => ['nullable', 'string', 'max:'.self::NOTES_MAX],

            'outputs' => ['required', 'array', 'min:1', 'max:'.($assembly ? 1 : self::MAX_ROWS)],
            'outputs.*' => ['array'],
            'outputs.*.id' => ['nullable', 'integer', 'min:1'],
            'outputs.*.productDetailId' => ['required', 'integer', 'min:1', 'distinct'],
            'outputs.*.expiredDate' => ['nullable', 'date_format:Y-m-d'],
            'outputs.*.qty' => $actual && $assembly
                ? ['required', 'gt:0', ...$quantity]
                : ['nullable', 'min:0', ...$quantity],
            'outputs.*.weightFactor' => $actual && ! $assembly
                ? ['required', 'gt:0', ...$quantity]
                : ['nullable'],

            'materials' => $actual && $assembly
                ? ['required', 'array', 'min:1', 'max:'.self::MAX_ROWS]
                : ['nullable', 'array'],
            'materials.*' => ['array'],
            'materials.*.id' => ['nullable', 'integer', 'min:1'],
            'materials.*.productDetailId' => $actual && $assembly
                ? ['required', 'integer', 'min:1', 'distinct']
                : ['nullable'],
            'materials.*.qty' => ['nullable', 'min:0', ...$quantity],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'outputs.required' => 'Add the product to make or the results to get.',
            'outputs.min' => 'Add the product to make or the results to get.',
            'outputs.max' => 'An assembly makes one product.',
            'outputs.*.productDetailId.required' => 'Choose a product.',
            'outputs.*.productDetailId.distinct' => 'Each product can be listed once.',
            'outputs.*.qty.required' => 'Enter the quantity made.',
            'outputs.*.weightFactor.required' => 'Enter the weight factor.',
            'materials.required' => 'Add at least one material.',
            'materials.min' => 'Add at least one material.',
            'materials.*.productDetailId.required' => 'Choose a product.',
            'materials.*.productDetailId.distinct' => 'Each material can be listed once.',
            'qty.gt' => 'The quantity must be more than 0.',
        ];
    }

    public function type(): SimpleManufacturingType
    {
        return SimpleManufacturingType::from((int) $this->validated('type'));
    }

    public function toDraft(): SimpleManufacturingDraft
    {
        $costing = SimpleManufacturingCosting::from((string) $this->validated('costing'));
        $type = $this->type();
        $takesMaterials = $costing === SimpleManufacturingCosting::Actual && $type === SimpleManufacturingType::Assembly;

        /** @var array<array-key, array<string, mixed>> $outputs Keyed as the browser sent them. */
        $outputs = $this->validated('outputs');
        /** @var array<array-key, array<string, mixed>> $materials */
        $materials = $takesMaterials ? ($this->validated('materials') ?? []) : [];

        return new SimpleManufacturingDraft(
            costing: $costing,
            type: $type,
            branchId: (int) $this->validated('branchId'),
            originLocationId: (int) $this->validated('originLocationId'),
            destinationLocationId: (int) $this->validated('destinationLocationId'),
            date: (string) $this->validatedString('date'),
            bomId: (int) $this->validated('bomId'),
            qty: self::number($this->validated('qty')) ?? 0,
            notes: $this->validatedString('notes'),
            outputs: array_map(static fn (array $output): SimpleManufacturingDraftItem => new SimpleManufacturingDraftItem(
                id: self::id($output['id'] ?? null),
                productDetailId: (int) $output['productDetailId'],
                qty: self::number($output['qty'] ?? null),
                expiredDate: is_string($output['expiredDate'] ?? null) && $output['expiredDate'] !== '' ? $output['expiredDate'] : null,
                weightFactor: self::number($output['weightFactor'] ?? null),
            ), array_values($outputs)),
            materials: array_map(static fn (array $material): SimpleManufacturingDraftItem => new SimpleManufacturingDraftItem(
                id: self::id($material['id'] ?? null),
                productDetailId: (int) $material['productDetailId'],
                qty: self::number($material['qty'] ?? null),
            ), array_values($materials)),
        );
    }

    private static function number(mixed $value): int|float|null
    {
        return is_numeric($value) ? $value + 0 : null;
    }

    private static function id(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
