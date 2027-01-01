<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rentang jumlah hanya terisi untuk layanan yang harganya dinyatakan per 1.000.
        Schema::table('products', function (Blueprint $table) {
            $table->string('service', 24)->nullable()->after('region');
            $table->unsignedBigInteger('min_qty')->nullable()->after('service');
            $table->unsignedBigInteger('max_qty')->nullable()->after('min_qty');
            $table->string('extra_input', 24)->nullable()->after('max_qty');
            $table->index(['environment', 'brand', 'service'], 'products_service_lookup');
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('quantity')->nullable()->after('zone');
            $table->json('service_snapshot')->nullable();
            $table->text('extra_data')->nullable()->after('quantity');
            $table->unsignedBigInteger('delivered_quantity')->nullable()->after('extra_data');
            // Hanya untuk pesanan sukses yang terkirim sebagian. Pesanan gagal selalu kembali penuh.
            $table->bigInteger('refunded_amount')->default(0)->after('cost');
            $table->bigInteger('refunded_cost')->default(0)->after('refunded_amount');
        });
    }

    public function down(): void
    {
        // Jurnal pengembalian sebagian tidak dapat dicocokkan lagi tanpa kolom ini.
        if (DB::table('transactions')->whereNotNull('quantity')->orWhere('refunded_amount', '!=', 0)->exists()) {
            throw new RuntimeException('Sudah ada pesanan per jumlah. Kolomnya diperlukan untuk memeriksa saldo.');
        }
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn(['quantity', 'service_snapshot', 'extra_data', 'delivered_quantity', 'refunded_amount', 'refunded_cost']));
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_service_lookup');
            $table->dropColumn(['service', 'min_qty', 'max_qty', 'extra_input']);
        });
    }
};
