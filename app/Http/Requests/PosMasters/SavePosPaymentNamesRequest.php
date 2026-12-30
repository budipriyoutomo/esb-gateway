<?php

namespace App\Http\Requests\PosMasters;

use App\Actions\PosMasters\PosPaymentMethods;
use App\Authorization\Permission;
use App\Models\ClosingPaymentMapping;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The ESB names of many POS payment methods at once (ADR-046). Blank
 * removes a name. Every method must be one the gateway knows.
 */
class SavePosPaymentNamesRequest extends FormRequest
{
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
            'names' => ['required', 'array', 'list', 'max:1000'],
            'names.*' => ['array'],
            'names.*.paymentMethod' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'names.*.esbName' => ['nullable', 'string', 'max:'.StorePosPaymentRequest::NAME_MAX],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(PosPaymentMethods $methods): array
    {
        return [function (Validator $validator) use ($methods): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $known = array_map(
                static fn (array $row): string => ClosingPaymentMapping::keyOf($row['paymentMethod']),
                $methods->all(),
            );

            foreach ($this->names() as $index => $row) {
                if (! in_array(ClosingPaymentMapping::keyOf($row['paymentMethod']), $known, true)) {
                    $validator->errors()->add("names.{$index}.esbName", 'The POS never sent this payment method. Reload the page and try again.');
                }
            }
        }];
    }

    /**
     * @return list<array{paymentMethod: string, esbName: string|null}>
     */
    public function names(): array
    {
        $names = [];

        foreach ((array) $this->input('names') as $row) {
            $esbName = is_array($row) && is_string($row['esbName'] ?? null) ? trim($row['esbName']) : '';

            $names[] = [
                'paymentMethod' => is_array($row) && is_string($row['paymentMethod'] ?? null) ? $row['paymentMethod'] : '',
                'esbName' => $esbName === '' ? null : $esbName,
            ];
        }

        return $names;
    }
}
