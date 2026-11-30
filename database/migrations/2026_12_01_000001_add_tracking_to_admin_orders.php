<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_orders', function (Blueprint $table): void {
            $table->string('status', 16)->default('placed');
            $table->string('tracking_number', 100)->nullable();
        });

        Schema::create('admin_order_status_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('admin_orders')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 16);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['order_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_order_status_changes');
        Schema::table('admin_orders', function (Blueprint $table): void {
            $table->dropColumn(['status', 'tracking_number']);
        });
    }
};
