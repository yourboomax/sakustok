<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Halaman beli dan daftar harga memfilter belasan ribu produk per lingkungan dan layanan.
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->index(['environment', 'brand', 'sku'], 'products_catalog_index');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_catalog_index');
        });
    }
};
