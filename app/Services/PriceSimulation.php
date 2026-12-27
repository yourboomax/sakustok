<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Validation\ValidationException;

class PriceSimulation
{
    public const LEVELS = ['member' => 'Member', 'reseller' => 'Reseller', 'vip' => 'VIP', 'mitra' => 'Mitra'];

    public const LIMIT = 10_000_000_000;

    public function referenceCost(Product $product): ?int
    {
        $price = $product->price;

        return $product->sellers()->available()->where('supplier', '!=', 'sandbox')
            ->when($price, fn ($query) => $query->where('cost', '<=', H2hPricing::ceiling($price->price, $price->min_margin, $price->markup_bps)))
            ->value('cost');
    }

    public function calculate(array $input, ?int $current, ?int $catalogMinimum): array
    {
        $cost = (int) $input['modal'];
        $minimum = max((int) $input['minimum'], $catalogMinimum ?? 0);
        $floor = $cost + (int) $input['biaya'] + $minimum;
        $rise = (int) $input['kenaikan'];
        if ($floor + $rise > self::LIMIT) {
            throw ValidationException::withMessages(['modal' => 'Harga minimum termasuk kenaikan melebihi Rp10.000.000.000.']);
        }

        $rows = [];
        foreach (self::LEVELS as $key => $label) {
            if (! isset($input[$key])) {
                continue;
            }

            $markup = (int) $input[$key];
            if ($input['unit'] === 'persen') {
                // Dua digit desimal persen, dibulatkan ke atas ke rupiah penuh.
                [$whole, $fraction] = array_pad(explode('.', str_replace(',', '.', $input[$key])), 2, '');
                $points = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
                $markup = intdiv($cost * $points + 9999, 10000);
            }

            $price = $cost + $markup;
            if ($price > self::LIMIT) {
                throw ValidationException::withMessages([$key => "Harga $label melebihi Rp10.000.000.000."]);
            }
            $profit = $markup - (int) $input['biaya'];
            $rows[$label] = [
                'price' => $price,
                'delta' => $current === null ? null : $price - $current,
                'profit' => $profit,
                'after' => $profit - $rise,
            ];
        }

        return compact('floor', 'rise', 'minimum', 'rows');
    }
}
