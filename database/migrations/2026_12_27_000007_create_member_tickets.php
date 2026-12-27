<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_tickets', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('transaction_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('deposit_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('topic', 24);
            $table->string('subject', 120);
            $table->string('status', 24);
            $table->timestamps();
            $table->unique(['user_id', 'request_id']);
            $table->index(['user_id', 'updated_at']);
            $table->index(['status', 'updated_at']);
        });

        Schema::create('ticket_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('member_tickets')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('request_id');
            $table->boolean('by_admin');
            $table->text('body');
            $table->dateTime('created_at');
            $table->unique(['actor_id', 'request_id']);
            $table->index(['ticket_id', 'id']);
        });
    }

    public function down(): void
    {
        if (DB::table('member_tickets')->exists() || DB::table('ticket_replies')->exists()) {
            throw new RuntimeException('Tiket dan percakapan bantuan harus dipertahankan.');
        }
        Schema::dropIfExists('ticket_replies');
        Schema::dropIfExists('member_tickets');
    }
};
