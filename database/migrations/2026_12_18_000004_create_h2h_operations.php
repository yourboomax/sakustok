<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('value');
        });
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users');
            $table->string('action');
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->json('before')->nullable();
            $table->json('after');
            $table->ipAddress('ip')->nullable();
            $table->timestamp('created_at');
        });
        Schema::create('api_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method', 12);
            $table->string('path');
            $table->ipAddress('ip')->nullable();
            $table->unsignedSmallInteger('status_code');
            $table->json('request');
            $table->json('response');
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at');
        });
        Schema::create('webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained();
            $table->string('url');
            $table->unsignedSmallInteger('attempt');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->timestamp('next_retry_at')->nullable()->index();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['transaction_id', 'attempt']);
        });
        Schema::create('deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('merchant_ref')->unique();
            $table->string('gateway_ref')->unique()->nullable();
            $table->string('method');
            $table->string('environment');
            $table->bigInteger('amount');
            $table->bigInteger('fee')->default(0);
            $table->string('status')->default('unpaid');
            $table->boolean('needs_review')->default(false);
            $table->timestamp('paid_at')->nullable();
            $table->dateTime('expired_at');
            $table->timestamps();
            $table->index(['status', 'expired_at']);
        });
    }

    public function down(): void
    {
        foreach (['deposits', 'webhook_deliveries', 'api_logs', 'audit_logs', 'settings'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
