<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\PriceSimulation;
use App\Services\TradingMode;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PriceSimulationController
{
    public function __invoke(Request $request, PriceSimulation $simulation, ?Product $product = null): View
    {
        abort_if($product && $product->environment !== TradingMode::current(), 404);
        $current = $product?->price?->price;
        $catalogMinimum = $product?->price?->min_margin;
        $reference = $product?->sellers()->available()->where('supplier', '!=', 'sandbox')->first()?->cost;
        $levels = PriceSimulation::LEVELS;
        $input = $product
            ? ['modal' => $reference, 'minimum' => $catalogMinimum, 'unit' => 'rupiah']
            : ['modal' => 10000, 'biaya' => 100, 'minimum' => 200, 'kenaikan' => 150,
                'unit' => 'rupiah', 'member' => 500, 'reseller' => 300, 'vip' => 250];

        if ($request->isMethod('post')) {
            $money = ['bail', 'regex:/^[0-9]{1,11}$/D', 'integer', 'between:0,'.PriceSimulation::LIMIT];
            $markup = $request->input('unit') === 'persen'
                ? ['bail', 'regex:/^(?:[0-9]{1,2}([.,][0-9]{1,2})?|100([.,]00?)?)$/D']
                : $money;
            $rules = [
                'modal' => ['required', ...$money, 'min:1'],
                'minimum' => ['required', ...$money, 'max:1000000000'],
                'biaya' => ['required', ...$money],
                'kenaikan' => ['required', ...$money],
                'unit' => ['required', 'in:rupiah,persen'],
            ];
            foreach ($levels as $key => $label) {
                $rules[$key] = [$key === 'mitra' ? 'nullable' : 'required', ...$markup];
            }
            $input = $request->validate($rules, [
                'required' => 'Isi :attribute.',
                'regex' => 'Periksa :attribute. Gunakan rupiah bulat atau persen 0–100 dengan maksimal dua desimal sesuai satuan.',
                'integer' => 'Isi :attribute dengan bilangan bulat tanpa nol di depan.',
                'between' => 'Nilai :attribute harus antara :min dan :max.',
                'min' => 'Modal harus positif.',
                'max' => 'Margin minimum maksimal Rp1.000.000.000.',
                'in' => 'Pilih satuan markup yang tersedia.',
            ]);
        }

        $result = $request->isMethod('post') ? $simulation->calculate($input, $current, $catalogMinimum) : null;

        return view('admin.simulation', compact('product', 'current', 'catalogMinimum', 'reference', 'levels', 'input', 'result'));
    }
}
