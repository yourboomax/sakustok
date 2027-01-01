<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_invitations', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('email', 254)->index();
            $table->foreignId('maker_id')->constrained('users');
            $table->foreignId('approver_id')->nullable()->constrained('users');
            $table->char('code_hash', 64)->nullable()->unique();
            $table->char('seal', 64)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('expires_at')->index();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->dateTime('used_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_invitations');
    }
};
