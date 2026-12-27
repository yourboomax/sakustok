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
            $table->timestamp('manual_submitted_at')->nullable();
            $table->text('manual_proof')->nullable();
            $table->char('manual_proof_hash', 64)->nullable()->unique();
            $table->char('manual_receipt_hash', 64)->nullable()->unique();
            $table->unsignedBigInteger('manual_approval_id')->nullable()->unique();
            $table->index(['method', 'status', 'manual_submitted_at'], 'deposits_manual_queue');
        });
    }

    public function down(): void
    {
        if (DB::table('deposits')->where('method', 'BINANCE')->orWhereNotNull('manual_proof')->exists()) {
            throw new RuntimeException('Pertahankan bukti pembayaran manual dan keputusan admin.');
        }
        Schema::table('deposits', function (Blueprint $table) {
            $table->dropIndex('deposits_manual_queue');
            $table->dropUnique(['manual_proof_hash']);
            $table->dropUnique(['manual_receipt_hash']);
            $table->dropUnique(['manual_approval_id']);
            $table->dropColumn(['manual_submitted_at', 'manual_proof', 'manual_proof_hash', 'manual_receipt_hash', 'manual_approval_id']);
        });
    }
};
