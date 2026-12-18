<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_events', function (Blueprint $table) {
            $table->id();
            $table->string('event', 64);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->ipAddress('ip')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->dateTime('created_at')->index();
            $table->index(['event', 'created_at', 'ip']);
        });
        Schema::create('fraud_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('rule', 64);
            $table->string('level', 16);
            $table->string('state', 16)->default('open');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->ipAddress('ip')->nullable();
            $table->string('subject_type', 32);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('summary');
            $table->json('evidence');
            $table->foreignId('reviewer_id')->nullable()->constrained('users');
            $table->string('note')->nullable();
            $table->dateTime('last_seen_at')->index();
            $table->timestamps();
            $table->index(['state', 'level']);
        });
        Schema::table('api_logs', function (Blueprint $table) {
            $table->index(['created_at', 'status_code', 'ip'], 'monitor_api_window');
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->index(['mode', 'created_at', 'user_id'], 'monitor_order_window');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', fn (Blueprint $table) => $table->dropIndex('monitor_order_window'));
        Schema::table('api_logs', fn (Blueprint $table) => $table->dropIndex('monitor_api_window'));
        Schema::dropIfExists('fraud_alerts');
        Schema::dropIfExists('security_events');
    }
};
