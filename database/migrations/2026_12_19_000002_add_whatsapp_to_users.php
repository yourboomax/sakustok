<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Satu nomor WhatsApp untuk satu akun agar pendaftaran massal lebih sulit.
            $table->string('whatsapp', 20)->nullable()->unique()->after('email');
            $table->timestamp('terms_accepted_at')->nullable()->after('whatsapp');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['whatsapp']);
            $table->dropColumn(['whatsapp', 'terms_accepted_at']);
        });
    }
};
