<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_cart_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained('item_details')->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->unique(['user_id', 'customer_id', 'item_id'], 'admin_cart_owner_item_unique');
        });

        Schema::create('admin_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('customer_name');
            $table->uuid('request_id');
            $table->unique(['user_id', 'customer_id', 'request_id'], 'admin_orders_checkout_unique');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'customer_id', 'id'], 'admin_orders_owner_index');
        });

        Schema::create('admin_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('admin_orders')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('item_details')->nullOnDelete();
            $table->string('name', 200);
            $table->string('sku', 100)->nullable();
            $table->decimal('unit_price', 10, 2);
            $table->unsignedInteger('quantity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_order_items');
        Schema::dropIfExists('admin_orders');
        Schema::dropIfExists('admin_cart_items');
    }
};
