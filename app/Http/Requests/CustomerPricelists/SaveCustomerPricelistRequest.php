<?php

namespace App\Http\Requests\CustomerPricelists;

use App\Authorization\Permission;
use App\Domain\Canonical\CustomerPricelistDraft;
use App\Domain\Canonical\PricelistDraftLine;
use App\Http\Requests\BaseFormRequest;

/**
 * Customer prices to create, or the one to replace a row with ([ESB-070]).
 *
 * Mirrors the vendor schemas: customer, currency and both dates required,
 * YYYY-MM-DD; POST /customer-pricelist takes at least one line
 * (formDetail[]), PATCH /customer-pricelist/{id} exactly one. The gateway
 * also requires the price (the vendor marks it optional, min 0) and holds
 * it to four decimals, like the supplier pricelist; the expiry is held to on
 * or after the price date (assumed; the vendor states no order).
 * customerName is display only.
 */
class SaveCustomerPricelistRequest extends BaseFormRequest
{
    /** A bound on lines; the vendor documents none. */
    public const MAX_LINES = 500;

    public function authorize(): bool
    {
        return $this->userHoldsAll(Permission::InvokeEsbOperations, Permission::ManageCustomerPricelists);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $maxLines = $this->isUpdate() ? 1 : self::MAX_LINES;

        return [
            'customerId' => ['required', 'integer', 'min:1'],
            'customerName' => ['nullable', 'string', 'max:120'],
            'currencyId' => ['required', 'integer', 'min:1'],
            'priceDate' => ['required', 'date_format:Y-m-d'],
            'expireDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:priceDate'],
            'lines' => ['required', 'array', 'min:1', 'max:'.$maxLines],
            'lines.*.productDetailId' => ['required', 'integer', 'min:1', 'distinct'],
            'lines.*.price' => ['required', 'numeric', 'min:0', 'max:9999999999999999', 'decimal:0,4'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.max' => $this->isUpdate()
                ? 'A saved customer price holds one product. Create a new pricelist for others.'
                : 'At most :max products can be priced at once.',
        ];
    }

    public function toDraft(): CustomerPricelistDraft
    {
        /** @var list<array{productDetailId: int|string, price: int|float|string}> $lines */
        $lines = $this->validated('lines');

        return new CustomerPricelistDraft(
            customerId: (int) $this->validatedInt('customerId'),
            currencyId: (int) $this->validatedInt('currencyId'),
            priceDate: (string) $this->validatedString('priceDate'),
            expireDate: (string) $this->validatedString('expireDate'),
            lines: array_map(
                static fn (array $line): PricelistDraftLine => new PricelistDraftLine(
                    productDetailId: (int) $line['productDetailId'],
                    price: is_numeric($line['price']) ? $line['price'] + 0 : 0,
                ),
                $lines,
            ),
        );
    }

    /**
     * "for PT Serlok Mulyosari" -- a new pricelist has no number.
     */
    public function displayName(): string
    {
        $customer = $this->validatedString('customerName');

        return 'for '.($customer ?? 'customer #'.$this->validatedInt('customerId'));
    }

    private function isUpdate(): bool
    {
        return $this->route('customerPricelistId') !== null;
    }
}
