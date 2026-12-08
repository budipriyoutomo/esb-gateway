<?php

namespace App\Support;

/**
 * The greetings a customer contact (PIC) may have ([ESB-074]). The ERP
 * requires a greetingID on every contact but documents no list of them
 * (docs/esb/open-questions.md 2.8), so the owner keeps the list in
 * config esb.customer_greetings: "1:Bapak,2:Ibu", or an id => label array.
 */
final class CustomerGreetings
{
    /**
     * @return array<int, string> id => label, in the configured order
     */
    public static function all(): array
    {
        $configured = config('esb.customer_greetings');

        if (is_array($configured)) {
            $greetings = [];

            foreach ($configured as $id => $label) {
                if (is_int($id) && $id > 0 && is_string($label) && trim($label) !== '') {
                    $greetings[$id] = trim($label);
                }
            }

            return $greetings;
        }

        return self::parse(is_string($configured) ? $configured : null);
    }

    /**
     * @return list<int>
     */
    public static function ids(): array
    {
        return array_keys(self::all());
    }

    /**
     * For a select: [{value, label}].
     *
     * @return list<array{value: int, label: string}>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::all() as $id => $label) {
            $options[] = ['value' => $id, 'label' => $label];
        }

        return $options;
    }

    /**
     * "1:Bapak, 2:Ibu" => [1 => 'Bapak', 2 => 'Ibu']. Malformed pairs are
     * left out.
     *
     * @return array<int, string>
     */
    public static function parse(?string $value): array
    {
        $greetings = [];

        foreach (explode(',', (string) $value) as $pair) {
            [$id, $label] = array_pad(explode(':', $pair, 2), 2, '');

            if (ctype_digit(trim($id)) && (int) trim($id) > 0 && trim($label) !== '') {
                $greetings[(int) trim($id)] = trim($label);
            }
        }

        return $greetings;
    }
}
