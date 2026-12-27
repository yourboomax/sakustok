<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->string('store_name', 60)->nullable());
    }

    public function down(): void
    {
        if (DB::table('users')->whereNotNull('store_name')->exists()) {
            throw new RuntimeException('Rollback ditolak. Nama toko member harus dipertahankan.');
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('store_name'));
    }
};
