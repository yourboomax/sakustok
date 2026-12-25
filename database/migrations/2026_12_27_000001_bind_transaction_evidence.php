<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->unsignedBigInteger('sn_approval_id')->nullable();
            $table->unsignedInteger('evidence_count')->default(0);
        });
        DB::table('supplier_evidence_anchors')->orderBy('transaction_id')->each(function ($anchor) {
            DB::table('transactions')->where('id', $anchor->transaction_id)->update(['evidence_count' => $anchor->evidence_count]);
        });
        DB::table('transactions')->where('status', 'pending')->whereIn('id', function ($query) {
            $query->select('transaction_id')->from('transaction_attempts')
                ->whereNotExists(fn ($rows) => $rows->selectRaw('1')->from('supplier_evidence')
                    ->whereColumn('transaction_attempt_id', 'transaction_attempts.id'));
        })->update(['needs_review' => true]);
    }

    public function down(): void
    {
        if (DB::table('transactions')->whereNotNull('sn_approval_id')->exists()) {
            throw new RuntimeException('Lepas SN sudah tercatat. Pertahankan otorisasinya.');
        }
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn(['sn_approval_id', 'evidence_count']));
    }
};
