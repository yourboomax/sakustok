<?php

use App\Support\GameRegion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->string('region', 8)->nullable()->after('brand'));

        $brands = DB::table('products')->whereNotNull('brand')->distinct()->pluck('brand')->filter(GameRegion::applies(...));
        if ($brands->isEmpty()) {
            return;
        }
        DB::table('products')->whereIn('brand', $brands->values())->select(['id', 'brand', 'name', 'sku'])
            ->chunkById(500, function ($products) {
                // Satu kueri per wilayah, karena satu merek dapat berisi ratusan paket.
                $products->groupBy(fn ($product) => GameRegion::detect($product->brand, $product->name, $product->sku) ?? '')
                    ->except('')->each(fn ($rows, $region) => DB::table('products')->whereIn('id', $rows->pluck('id'))->update(['region' => $region]));
            });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('region'));
    }
};
