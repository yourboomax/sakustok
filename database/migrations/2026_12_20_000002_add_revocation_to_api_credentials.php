<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_credentials', function (Blueprint $table) {
            $table->timestamp('revoked_at')->nullable()->after('last_used_at');
            $table->string('revoked_reason', 200)->nullable()->after('revoked_at');
        });
    }

    public function down(): void
    {
        Schema::table('api_credentials', function (Blueprint $table) {
            $table->dropColumn(['revoked_at', 'revoked_reason']);
        });
    }
};
