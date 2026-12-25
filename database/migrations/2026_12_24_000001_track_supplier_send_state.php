<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transaction_attempts', function (Blueprint $table) {
            // reserved: upaya dibuat, belum ada izin I/O. started: izin I/O diklaim sebelum HTTP.
            // unsent: pemulihan membuktikan tidak ada I/O. NULL: upaya lama tanpa bukti, jangan dipulihkan.
            $table->string('send_state', 16)->nullable();
        });
    }

    public function down(): void
    {
        // send_state adalah bukti upaya pernah atau tidak pernah dikirim. Jangan dibuang diam-diam.
        if (DB::table('transaction_attempts')->whereNotNull('send_state')->exists()) {
            throw new RuntimeException('Rollback ditolak, tidak ada yang diubah. Status kirim upaya pemasok akan hilang. Kembalikan kode aplikasi tanpa migrate:rollback.');
        }
        Schema::table('transaction_attempts', function (Blueprint $table) {
            $table->dropColumn('send_state');
        });
    }
};
