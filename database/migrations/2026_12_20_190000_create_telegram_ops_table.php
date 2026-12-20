<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_ops', function (Blueprint $table) {
            $table->string('environment')->primary();
            $table->bigInteger('revision')->default(0);
            $table->bigInteger('available')->default(0);
            $table->text('incidents');
            $table->string('result')->default('belum diperiksa');
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('sent_at')->nullable();
        });
        foreach (['live', 'testing', 'mock'] as $mode) {
            DB::table('telegram_ops')->insert(['environment' => $mode, 'incidents' => '{}']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_ops');
    }
};
