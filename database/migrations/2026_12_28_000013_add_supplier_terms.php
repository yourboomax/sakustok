<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pesanan ke Omnisaku harus menyebut jenis, wilayah dan versi isian persis seperti katalognya.
        Schema::table('catalog_offers', fn (Blueprint $table) => $table->json('terms')->nullable()->after('available'));
        Schema::table('supplier_products', fn (Blueprint $table) => $table->json('terms')->nullable()->after('is_blocked'));
        Schema::table('catalog_syncs', function (Blueprint $table) {
            $table->string('version', 64)->nullable()->after('status');
            // Null berarti pemasok tidak menyatakan apakah pesanan sedang dibuka.
            $table->boolean('accepting')->nullable()->after('version');
        });
    }

    public function down(): void
    {
        Schema::table('catalog_syncs', fn (Blueprint $table) => $table->dropColumn(['version', 'accepting']));
        Schema::table('supplier_products', fn (Blueprint $table) => $table->dropColumn('terms'));
        Schema::table('catalog_offers', fn (Blueprint $table) => $table->dropColumn('terms'));
    }
};
