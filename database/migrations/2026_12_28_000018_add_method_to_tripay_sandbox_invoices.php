<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tripay_sandbox_invoices', function (Blueprint $table) {
            // Semua tagihan sebelum migrasi ini diterbitkan lewat Mandiri VA.
            $table->string('method', 40)->default('MANDIRIVA');
            $table->string('method_name', 100)->default('Mandiri Virtual Account');
        });
    }

    public function down(): void
    {
        if (DB::table('tripay_sandbox_invoices')->where('method', '!=', 'MANDIRIVA')->exists()) {
            throw new RuntimeException('Pertahankan metode pada tagihan TriPay yang sudah terbit.');
        }
        Schema::table('tripay_sandbox_invoices', function (Blueprint $table) {
            $table->dropColumn(['method', 'method_name']);
        });
    }
};
