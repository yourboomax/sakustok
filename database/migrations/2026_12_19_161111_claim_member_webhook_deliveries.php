<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->uuid('event_id')->nullable();
            $table->uuid('claim_token')->nullable();
            $table->timestamp('post_started_at')->nullable();
            $table->string('outcome', 24)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->dropColumn(['event_id', 'claim_token', 'post_started_at', 'outcome']);
        });
    }
};
