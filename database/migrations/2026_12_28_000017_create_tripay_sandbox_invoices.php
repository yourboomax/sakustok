<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tidak ada foreign key ke akun, deposit, pesanan, maupun jurnal produksi.
        Schema::create('tripay_sandbox_invoices', function (Blueprint $table) {
            $table->string('merchant_ref', 40)->primary();
            $table->string('reference', 100)->nullable()->unique();
            $table->char('owner_hash', 64);
            $table->char('merchant_hash', 64);
            $table->unsignedBigInteger('nominal');
            $table->unsignedBigInteger('fee_customer');
            $table->unsignedBigInteger('fee_merchant');
            $table->string('status', 16);
            $table->text('payment_code')->nullable();
            $table->dateTime('expired_at');
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('callback_at')->nullable();
            $table->timestamps();
            $table->index(['owner_hash', 'expired_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tripay_sandbox_invoices');
    }
};
