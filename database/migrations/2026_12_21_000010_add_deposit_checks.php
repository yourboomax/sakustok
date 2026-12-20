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
            $table->string('invoice_mac', 64)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->unsignedSmallInteger('check_count')->default(0);
            $table->string('check_result', 40)->nullable();
            $table->index(['environment', 'status', 'checked_at'], 'deposit_checks');
        });

        // No trusted binding can be reconstructed for previously issued invoices.
        DB::table('deposits')->where('environment', 'live')->where('status', 'unpaid')
            ->whereNull('invoice_mac')->update(['needs_review' => true, 'check_result' => 'review-invoice']);
    }

    public function down(): void
    {
        Schema::table('deposits', function (Blueprint $table) {
            $table->dropIndex('deposit_checks');
            $table->dropColumn(['checked_at', 'check_count', 'check_result', 'invoice_mac']);
        });
    }
};
