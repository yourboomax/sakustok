<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->uuid('request_id')->nullable()->unique();
        });
        Schema::create('reconciliations', function (Blueprint $table) {
            $table->id();
            $table->date('day')->unique();
            $table->bigInteger('expected');
            $table->bigInteger('reported')->nullable();
            $table->integer('wallet_mismatches');
            $table->integer('unresolved');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliations');
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropUnique(['request_id']);
            $table->dropColumn('request_id');
        });
    }
};
