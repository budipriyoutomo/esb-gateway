<?php

namespace App\Actions\ClosingRecaps;

use App\Models\ClosingOutletMapping;
use App\Models\ClosingPaymentMapping;
use App\Models\ClosingRecap;

/**
 * The payment methods the POS sent in the recaps' sales, and those mapped
 * ahead of any recap, each with its ERP accounts (ADR-042). The recaps are
 * few per outlet and day, and only their sales are read. No ESB call.
 */
class ListClosingPayments
{
    /**
     * By name; a method spelled in several cases is one, as first seen.
     *
     * @return list<array{paymentMethod: string, recaps: int, outlets: list<string>, mappings: list<ClosingPaymentMapping>}>
     */
    public function handle(): array
    {
        /** @var array<string, array{paymentMethod: string, recaps: int, outlets: list<string>, mappings: list<ClosingPaymentMapping>}> $methods */
        $methods = [];

        foreach (ClosingRecap::query()->whereNotNull('sales')->select(['id', 'outlet_code', 'sales'])->lazyById(200) as $recap) {
            $inRecap = [];

            foreach ($recap->sales ?? [] as $sales) {
                foreach ($sales['payments'] ?? [] as $payment) {
                    $method = trim((string) ($payment['paymentMethod'] ?? ''));
                    $key = ClosingPaymentMapping::keyOf($method);

                    if ($method === '' || isset($inRecap[$key])) {
                        continue;
                    }

                    $inRecap[$key] = true;
                    $methods[$key] ??= ['paymentMethod' => $method, 'recaps' => 0, 'outlets' => [], 'mappings' => []];
                    $methods[$key]['recaps']++;

                    if (! in_array($recap->outlet_code, $methods[$key]['outlets'], true)) {
                        $methods[$key]['outlets'][] = $recap->outlet_code;
                    }
                }
            }
        }

        foreach (ClosingPaymentMapping::query()->orderBy('outlet_code')->get() as $mapping) {
            $key = ClosingPaymentMapping::keyOf($mapping->payment_method);
            $methods[$key] ??= ['paymentMethod' => $mapping->payment_method, 'recaps' => 0, 'outlets' => [], 'mappings' => []];
            $methods[$key]['mappings'][] = $mapping;
        }

        ksort($methods);

        return array_values($methods);
    }

    /**
     * The outlets a payment account can be set for: those seen in recaps or
     * mapped to a branch, with the branch name when mapped.
     *
     * @return list<array{code: string, name: string|null}>
     */
    public function outlets(): array
    {
        $outlets = [];

        foreach (ClosingRecap::query()->distinct()->pluck('outlet_code') as $code) {
            $outlets[ClosingPaymentMapping::outletOf($code)] = null;
        }

        foreach (ClosingOutletMapping::query()->get(['outlet_code', 'branch_name']) as $mapping) {
            $outlets[ClosingPaymentMapping::outletOf($mapping->outlet_code)] = $mapping->branch_name;
        }

        $list = [];

        foreach ($outlets as $code => $name) {
            $list[] = ['code' => (string) $code, 'name' => $name];
        }

        usort($list, static fn (array $a, array $b): int => strcmp($a['code'], $b['code']));

        return $list;
    }
}
