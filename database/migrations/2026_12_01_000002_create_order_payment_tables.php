<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_payment_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('admin_orders')->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('reference', 40)->unique();
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('status', 24);
            $table->string('gateway_link_id', 100)->nullable();
            $table->string('gateway_payment_id', 100)->nullable();
            $table->text('checkout_url')->nullable();
            $table->unsignedBigInteger('refunded_amount')->default(0);
            $table->timestamps();
            $table->unique(['provider', 'gateway_link_id']);
            $table->unique(['provider', 'gateway_payment_id']);
            $table->index(['order_id', 'id']);
        });

        Schema::create('order_payment_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_attempt_id')->constrained('order_payment_attempts')->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('event_id', 150);
            $table->string('status', 24);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['provider', 'event_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_payment_events');
        Schema::dropIfExists('order_payment_attempts');
    }
};
