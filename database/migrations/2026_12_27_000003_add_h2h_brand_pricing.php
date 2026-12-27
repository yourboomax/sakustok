<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('h2h_brand_markups', function (Blueprint $table) {
            $table->id();
            $table->string('environment', 20);
            $table->string('brand', 100);
            $table->unsignedSmallInteger('basic_bps');
            $table->unsignedSmallInteger('special_bps');
            $table->timestamps();
            $table->unique(['environment', 'brand']);
        });

        DB::table('h2h_brand_markups')->insert([
            'environment' => 'live', 'brand' => 'mobile legends', 'basic_bps' => 300,
            'special_bps' => 200, 'created_at' => now(), 'updated_at' => now(),
        ]);
        Schema::table('users', function (Blueprint $table) {
            $table->string('h2h_level', 12)->default('basic');
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('pricing_level', 12)->default('basic');
        });
        Schema::table('product_prices', function (Blueprint $table) {
            // Tarif yang benar-benar dipakai saat harga terakhir diterbitkan.
            $table->unsignedSmallInteger('markup_bps')->default(0);
            $table->unsignedSmallInteger('special_bps')->default(0);
            $table->bigInteger('special_price')->nullable();
        });

        Schema::create('catalog_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('previous_price')->nullable();
            $table->bigInteger('previous_special_price')->nullable();
            $table->bigInteger('special_price')->nullable();
            $table->bigInteger('price')->nullable();
            $table->string('previous_status', 20);
            $table->string('status', 20);
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        if (DB::table('users')->where('h2h_level', '!=', 'basic')->exists()
            || DB::table('transactions')->where('pricing_level', 'special')->exists()
            || DB::table('product_prices')->whereNotNull('special_price')->exists()
            || DB::table('catalog_changes')->exists()
            || DB::table('audit_logs')->whereIn('action', ['pricing.brand_updated', 'level.manual_revoked'])->exists()) {
            throw new RuntimeException('Rollback ditolak. Riwayat harga dan level member harus dipertahankan.');
        }
        Schema::dropIfExists('catalog_changes');
        Schema::table('product_prices', fn (Blueprint $table) => $table->dropColumn(['markup_bps', 'special_bps', 'special_price']));
        Schema::table('transactions', fn (Blueprint $table) => $table->dropColumn('pricing_level'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('h2h_level'));
        Schema::dropIfExists('h2h_brand_markups');
    }
};
