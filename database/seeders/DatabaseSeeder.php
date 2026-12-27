<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Product;
use App\Services\Suppliers\MockDriver;
use App\Services\TradingMode;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Di pemasangan nyata db:seed hanya menyiapkan SKU untuk kunci Development. Menjalankannya ulang tidak mengubah apa pun.
        foreach (MockDriver::PRODUCTS as $sku => [$name, $cost]) {
            $this->add('sandbox', $sku, 'Development', $name, $cost);
        }
        if (app()->runningUnitTests() && TradingMode::current() === 'mock') {
            $this->add('mock', 'ML86', 'Mobile Legends', '86 Diamonds', 19000, true);
            $this->add('mock', 'ML172', 'Mobile Legends', '172 Diamonds', 38000, true);
            $this->add('mock', 'FF70', 'Free Fire', '70 Diamonds', 9000);
            $this->add('mock', 'TSEL10', 'Telkomsel', 'Pulsa 10.000', 10500);
        }
    }

    private function add(string $environment, string $sku, string $brand, string $name, int $cost, bool $zone = false): void
    {
        DB::transaction(function () use ($environment, $sku, $brand, $name, $cost, $zone) {
            $product = Product::firstOrCreate(['sku' => $sku], [
                'name' => $name, 'brand' => $brand, 'needs_zone' => $zone, 'environment' => $environment, 'status' => 'active',
            ]);
            if ($product->environment !== $environment) {
                return;
            }
            $type = $environment === 'sandbox' ? 'sandbox' : ($brand === 'Telkomsel' ? 'pulsa' : 'game');
            $category = Category::firstOrCreate(['slug' => $type], ['name' => $environment === 'sandbox' ? $brand : ucfirst($type), 'type' => $type]);
            if (! $product->category_id) {
                $product->update(['category_id' => $category->id]);
            }
            $product->price()->firstOrCreate(['tier' => 'public'], ['price' => $cost + 500, 'min_margin' => 500]);
            $product->sellers()->firstOrCreate(['buyer_sku_code' => $environment === 'mock' ? 'DEMO-'.$sku : $sku], [
                'supplier' => $environment, 'cost' => $cost, 'is_active' => true,
            ]);
        });
    }
}
