<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deposits', function (Blueprint $table) {
            $table->unsignedSmallInteger('unique_code')->default(0);
            $table->unsignedBigInteger('reserved_total')->nullable();
            $table->text('payment_data')->nullable();
            $table->unique(['reserved_total', 'method', 'environment'], 'deposits_active_total');
        });
    }

    public function down(): void
    {
        if (DB::table('deposits')->whereNotNull('payment_data')->orWhere('unique_code', '>', 0)->exists()) {
            throw new RuntimeException('Pertahankan kode unik dan instruksi pembayaran pada tagihan yang sudah dibuat.');
        }

        Schema::table('deposits', function (Blueprint $table) {
            $table->dropUnique('deposits_active_total');
            $table->dropColumn(['payment_data', 'unique_code', 'reserved_total']);
        });
    }
};
