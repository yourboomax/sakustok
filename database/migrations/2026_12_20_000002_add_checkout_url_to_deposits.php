<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Simpan tautan halaman bayar agar tagihan yang belum dibayar bisa dibuka lagi dari riwayat.
    public function up(): void
    {
        Schema::table('deposits', function (Blueprint $table) {
            $table->string('checkout_url', 255)->nullable()->after('gateway_ref');
            // Riwayat deposit selalu difilter per member lalu diurutkan terbaru.
            $table->index(['user_id', 'id'], 'deposits_member_recent_index');
        });
    }

    public function down(): void
    {
        Schema::table('deposits', function (Blueprint $table) {
            // InnoDB dapat membuang indeks otomatis FK ketika indeks gabungan dibuat.
            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
                && ! Schema::hasIndex('deposits', ['user_id'])) {
                $table->index('user_id');
            }
            $table->dropIndex('deposits_member_recent_index');
            $table->dropColumn('checkout_url');
        });
    }
};
