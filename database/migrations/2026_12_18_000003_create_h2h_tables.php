<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('member');
            $table->string('status')->default('active');
        });

        Schema::create('api_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('mode', 20)->default('production');
            $table->string('api_key_hash', 64)->unique();
            $table->string('api_key_prefix', 16);
            $table->text('secret');
            $table->json('ip_whitelist')->nullable();
            $table->string('webhook_url')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'mode']);
        });

        Schema::create('balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->bigInteger('amount')->default(0);
            $table->timestamps();
        });

        Schema::create('balance_mutations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->bigInteger('amount');
            $table->bigInteger('balance_after');
            $table->string('reference_type', 40);
            $table->unsignedBigInteger('reference_id');
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
            $table->unique(['reference_type', 'reference_id', 'type'], 'unique_ledger_entry');
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('type', 30);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sku', 64)->unique();
            $table->string('environment', 20);
            $table->string('name');
            $table->string('brand')->nullable();
            $table->string('status', 20)->default('inactive');
            $table->boolean('locked')->default(false);
            $table->boolean('needs_zone')->default(false);
            $table->timestamps();
            $table->index(['status', 'category_id']);
        });

        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('tier', 30)->default('public');
            $table->bigInteger('price');
            $table->bigInteger('min_margin')->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'tier']);
        });

        Schema::create('supplier_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('supplier', 30)->default('digiflazz');
            $table->string('buyer_sku_code');
            $table->string('seller_name')->nullable();
            $table->bigInteger('cost');
            $table->unsignedSmallInteger('priority')->default(100);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_blocked')->default(false);
            $table->timestamps();
            $table->unique(['supplier', 'buyer_sku_code']);
            $table->index(['product_id', 'is_active', 'is_blocked', 'priority']);
        });

        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->string('trx_id')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('ref_id', 100);
            $table->string('sku', 64);
            $table->string('environment', 20);
            $table->bigInteger('max_cost');
            $table->foreignId('product_id')->constrained();
            $table->string('destination', 191);
            $table->string('zone', 100)->nullable();
            $table->bigInteger('price');
            $table->bigInteger('cost');
            $table->string('status', 20)->default('pending');
            $table->string('sn')->nullable();
            $table->string('message')->nullable();
            $table->string('channel', 20)->default('api');
            $table->string('mode', 20)->default('production');
            $table->foreignId('supplier_product_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('needs_review')->default(false);
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'ref_id']);
            $table->index(['status', 'updated_at']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('transaction_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('supplier_ref_id', 100)->unique();
            $table->json('request')->nullable();
            $table->json('raw_response')->nullable();
            $table->string('result', 20)->default('pending');
            $table->timestamps();
            $table->index(['transaction_id', 'result']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_attempts');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('supplier_products');
        Schema::dropIfExists('product_prices');
        Schema::dropIfExists('products');
        Schema::dropIfExists('categories');
        Schema::dropIfExists('balance_mutations');
        Schema::dropIfExists('balances');
        Schema::dropIfExists('api_credentials');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['role', 'status']);
        });
    }
};
