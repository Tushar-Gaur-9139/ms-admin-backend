<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table): void {
            $table->engine('InnoDB');
            $table->charset('utf8mb4');

            $table->id();
            $table->foreignId('brand_id');
            $table->string('name', 150);
            $table->string('type', 50);
            $table->string('img', 255)->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
            $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate();
            $table->softDeletes();

            $table->index('brand_id', 'idx_products_brand');
            $table->index('type', 'idx_products_type');
            $table->foreign('brand_id', 'fk_products_brand')->references('id')->on('brands');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
