<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_syncs', function (Blueprint $table) {
            $table->id();
            $table->string('source', 24);
            $table->string('environment', 20);
            $table->foreignId('actor_id')->nullable()->constrained('users');
            $table->string('status', 16);
            $table->string('message')->nullable();
            $table->unsignedInteger('received')->default(0);
            $table->unsignedInteger('mapped')->default(0);
            $table->unsignedInteger('repriced')->default(0);
            $table->unsignedInteger('unavailable')->default(0);
            $table->timestamps();
            $table->index(['source', 'environment', 'status']);
        });
        Schema::create('catalog_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_sync_id')->constrained();
            $table->string('source', 24);
            $table->string('environment', 20);
            $table->string('buyer_sku_code', 128);
            $table->string('product_name');
            $table->string('brand');
            $table->string('category');
            $table->string('seller_name');
            $table->bigInteger('cost');
            $table->boolean('available');
            $table->timestamps();
            $table->unique(['source', 'environment', 'buyer_sku_code'], 'catalog_offer_identity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_offers');
        Schema::dropIfExists('catalog_syncs');
    }
};
