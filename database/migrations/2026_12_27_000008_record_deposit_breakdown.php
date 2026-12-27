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
            // amount tetap saldo bersih. fee tetap biaya pelanggan dari gateway.
            $table->uuid('quote_id')->nullable()->unique();
            $table->timestamp('terms_accepted_at')->nullable();
            $table->unsignedBigInteger('admin_fee')->default(0);
            $table->unsignedSmallInteger('deduction_bps')->default(0);
            $table->unsignedBigInteger('deduction')->default(0);
            $table->unsignedBigInteger('merchant_fee')->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('deposits')->whereNotNull('quote_id')->exists()) {
            throw new RuntimeException('Ada tagihan dengan rincian biaya. Pertahankan bukti persetujuan dan nominal tagihan.');
        }

        Schema::table('deposits', function (Blueprint $table) {
            $table->dropUnique(['quote_id']);
            $table->dropColumn(['quote_id', 'terms_accepted_at', 'admin_fee', 'deduction_bps', 'deduction', 'merchant_fee']);
        });
    }
};
