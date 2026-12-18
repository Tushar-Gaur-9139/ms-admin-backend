<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_orders', function (Blueprint $table): void {
            $table->string('source', 16)->default('admin')->index();
            $table->string('payment_preference', 16)->nullable();
            $table->json('delivery_address')->nullable();
        });
        Schema::create('store_checkouts', function (Blueprint $table): void {
            $table->uuid('request_id')->primary();
            $table->string('payload_hash', 64);
            $table->foreignId('order_id')->nullable()->constrained('admin_orders')->restrictOnDelete();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_checkouts');
        Schema::table('admin_orders', function (Blueprint $table): void {
            $table->dropIndex(['source']);
            $table->dropColumn(['source', 'payment_preference', 'delivery_address']);
        });
    }
};
