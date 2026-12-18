<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_order_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_product_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('actor_id');
            $table->json('before');
            $table->json('after');
            $table->timestamp('created_at');
            $table->index(['product_id', 'created_at']);
            $table->index(['supplier_product_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_order_logs');
    }
};
