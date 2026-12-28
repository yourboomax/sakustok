<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_notifications', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 32);
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('target_id');
            $table->unsignedBigInteger('amount')->nullable();
            $table->dateTime('created_at')->index();
            $table->unique(['kind', 'source_id']);
        });
        Schema::create('admin_inboxes', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('last_read')->default(0);
            $table->string('mail_groups')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_inboxes');
        Schema::dropIfExists('admin_notifications');
    }
};
