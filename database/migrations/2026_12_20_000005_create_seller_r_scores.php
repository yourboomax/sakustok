<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_product_id')->unique()->constrained('supplier_products')->cascadeOnDelete();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('successes')->default(0);
            $table->unsignedInteger('failures')->default(0);
            // Rata-rata detik sampai status final untuk upaya yang berhasil.
            $table->unsignedInteger('avg_final_seconds')->nullable();
            // 0-1000 hasil pembobotan sukses, kecepatan, dan jumlah sampel.
            $table->unsignedSmallInteger('score')->default(0);
            $table->timestamp('scored_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_scores');
    }
};
