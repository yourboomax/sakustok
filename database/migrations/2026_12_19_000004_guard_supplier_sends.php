<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->ulid('send_token')->nullable();
            $table->char('buyer_hash', 64)->nullable();
        });
        Schema::table('transaction_attempts', function (Blueprint $table) {
            $table->boolean('initial_rejection')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['send_token', 'buyer_hash']);
        });
        Schema::table('transaction_attempts', function (Blueprint $table) {
            $table->dropColumn('initial_rejection');
        });
    }
};
