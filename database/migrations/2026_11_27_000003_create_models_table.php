<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('models', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->charset('utf8mb4');

            $table->id();
            $table->foreignId('brand_id');
            $table->foreignId('product_id');
            $table->string('model_number', 100);
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();
            $table->softDeletes();

            $table->unique(['product_id', 'model_number'], 'uq_models_product_model');
            $table->index('brand_id', 'idx_models_brand');
            $table->foreign('brand_id', 'fk_models_brand')->references('id')->on('brands');
            $table->foreign('product_id', 'fk_models_product')->references('id')->on('products');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('models');
    }
};
