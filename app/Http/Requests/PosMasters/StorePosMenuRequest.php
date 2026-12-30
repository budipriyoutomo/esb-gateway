<?php

namespace App\Http\Requests\PosMasters;

use App\Authorization\Permission;
use App\Domain\Canonical\MasterMenuDraft;
use App\Http\Requests\BaseFormRequest;

/**
 * A POS menu to create in the ESB ([ESB-077]), checked against the vendor's
 * sizes first. Tax and other tax have no default: the person says which.
 */
class StorePosMenuRequest extends BaseFormRequest
{
    public const CODE_MAX = 50;

    public const NAME_MAX = 100;

    public const SHORT_NAME_MAX = 50;

    public const ACCOUNT_MAX = 20;

    public function authorize(): bool
    {
        return $this->userHoldsAll(
            Permission::InvokeEsbOperations,
            Permission::ViewClosingRecaps,
            Permission::ManageMenus,
            Permission::ManageClosingMappings,
        );
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $account = ['required', 'string', 'max:'.self::ACCOUNT_MAX];

        return [
            'code' => ['required', 'string', 'max:'.self::CODE_MAX],
            'name' => ['required', 'string', 'max:'.self::NAME_MAX],
            'shortName' => ['required', 'string', 'max:'.self::SHORT_NAME_MAX],
            'categoryDetailId' => ['required', 'integer', 'min:1'],
            'salesAccount' => $account,
            'cogsAccount' => $account,
            'discountAccount' => $account,
            'tax' => ['required', 'integer', 'in:0,1,2'],
            'otherTax' => ['required', 'boolean'],
            'bomId' => ['nullable', 'integer', 'min:1'],
            'bomName' => ['nullable', 'required_with:bomId', 'string', 'max:255'],
            'templates' => ['present', 'array', 'list', 'max:200'],
            'templates.*' => ['array'],
            'templates.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'templates.*.price' => ['required', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,4'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'categoryDetailId.required' => 'Choose a menu category.',
            'tax.required' => 'Choose the tax.',
            'otherTax.required' => 'Choose whether other tax applies.',
            '*Account.max' => 'The ERP takes account descriptions of at most :max characters.',
        ];
    }

    public function toDraft(): MasterMenuDraft
    {
        /** @var list<array{id: int|string, price: int|float|string}> $templates */
        $templates = $this->validated('templates');

        return new MasterMenuDraft(
            code: (string) $this->validatedString('code'),
            name: (string) $this->validatedString('name'),
            shortName: (string) $this->validatedString('shortName'),
            categoryDetailId: (int) $this->validatedInt('categoryDetailId'),
            salesAccount: (string) $this->validatedString('salesAccount'),
            cogsAccount: (string) $this->validatedString('cogsAccount'),
            discountAccount: (string) $this->validatedString('discountAccount'),
            tax: (int) $this->validatedInt('tax'),
            otherTax: $this->boolean('otherTax'),
            bomId: $this->validatedInt('bomId'),
            bomName: $this->validatedString('bomName'),
            templates: array_map(
                static fn (array $template): array => ['id' => (int) $template['id'], 'price' => is_int($template['price']) ? $template['price'] : (float) $template['price']],
                $templates,
            ),
        );
    }
}
