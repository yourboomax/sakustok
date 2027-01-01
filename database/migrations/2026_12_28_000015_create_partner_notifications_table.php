<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_notifications', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('event', 24);
            $table->string('reference', 100)->nullable();
            $table->timestamp('received_at');
            $table->timestamp('available_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->index(['event', 'processed_at', 'available_at'], 'partner_notification_pending');
            $table->index('processed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_notifications');
    }
};
