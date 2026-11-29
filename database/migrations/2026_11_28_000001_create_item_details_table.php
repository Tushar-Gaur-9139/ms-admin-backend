<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('item_details', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->charset('utf8mb4');

            $table->id();
            $table->foreignId('brand_id');
            $table->foreignId('product_id');
            $table->foreignId('model_id');
            $table->string('name', 200);
            $table->string('sku', 100)->nullable();
            $table->string('img', 255)->nullable();
            $table->decimal('buy_price', 10, 2)->default('0.00');
            $table->decimal('sell_price', 10, 2)->default('0.00');
            $table->unsignedInteger('quantity')->default(0);
            $table->tinyInteger('status')->default(1);
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();
            $table->softDeletes();

            $table->unique('sku', 'uq_items_sku');
            $table->index('brand_id', 'idx_items_brand');
            $table->index('product_id', 'idx_items_product');
            $table->index('model_id', 'idx_items_model');

            $table->foreign('brand_id', 'fk_items_brand')->references('id')->on('brands');
            $table->foreign('product_id', 'fk_items_product')->references('id')->on('products');
            $table->foreign('model_id', 'fk_items_model')->references('id')->on('models');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_details');
    }
};
