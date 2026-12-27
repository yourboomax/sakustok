<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('partner_code', 16)->nullable()->unique();
            $table->string('security_pin_hash')->nullable();
            $table->bigInteger('low_balance_threshold')->nullable();
        });

        Schema::create('reseller_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sponsor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('member_id')->unique()->constrained('users')->restrictOnDelete();
            $table->dateTime('created_at');
            $table->index(['sponsor_id', 'id']);
        });

        Schema::create('member_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $table->uuid('request_id');
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->bigInteger('amount');
            $table->string('source_mac', 64);
            $table->string('code_hash', 64)->nullable()->unique();
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['sender_id', 'request_id']);
            $table->index(['status', 'expires_at']);
            $table->index(['sender_id', 'kind', 'id']);
            $table->index(['recipient_id', 'kind', 'id']);
        });
    }

    public function down(): void
    {
        if (DB::table('member_transfers')->exists() || DB::table('reseller_links')->exists()
            || DB::table('users')->whereNotNull('partner_code')->orWhereNotNull('security_pin_hash')->orWhereNotNull('low_balance_threshold')->exists()) {
            throw new RuntimeException('Riwayat saldo, PIN dan data jaringan reseller harus dipertahankan.');
        }
        Schema::dropIfExists('member_transfers');
        Schema::dropIfExists('reseller_links');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['partner_code']);
            $table->dropColumn(['partner_code', 'security_pin_hash', 'low_balance_threshold']);
        });
    }
};
