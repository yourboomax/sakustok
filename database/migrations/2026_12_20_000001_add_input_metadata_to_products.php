<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('input_profile', 24)->nullable()->after('needs_zone');
            $table->string('zone_profile', 24)->nullable()->after('input_profile');
            $table->string('zone_label', 40)->nullable()->after('zone_profile');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['input_profile', 'zone_profile', 'zone_label']);
        });
    }
};
