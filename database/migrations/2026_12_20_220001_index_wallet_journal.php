<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('balance_mutations', function (Blueprint $table) {
            $table->index(['user_id', 'id'], 'wallet_journal_latest');
        });
    }

    public function down(): void
    {
        Schema::table('balance_mutations', function (Blueprint $table) {
            $table->dropIndex('wallet_journal_latest');
        });
    }
};
