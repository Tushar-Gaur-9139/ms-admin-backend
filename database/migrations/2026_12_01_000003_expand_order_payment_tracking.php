<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->string('gateway_order_id', 100)->nullable();
            $table->string('activity_payment_id', 100)->nullable();
            $table->unsignedBigInteger('activity_at')->nullable();
            $table->unique(['provider', 'gateway_order_id']);
        });

        Schema::table('order_payment_events', function (Blueprint $table): void {
            $table->boolean('applied')->default(true);
        });

        Schema::create('order_payment_refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payment_attempt_id')->constrained('order_payment_attempts')->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('gateway_refund_id', 100);
            $table->unsignedBigInteger('amount');
            $table->string('status', 16);
            $table->timestamps();
            $table->unique(['provider', 'gateway_refund_id']);
            $table->index(['payment_attempt_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_payment_refunds');
        Schema::table('order_payment_events', function (Blueprint $table): void {
            $table->dropColumn('applied');
        });
        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->dropUnique(['provider', 'gateway_order_id']);
            $table->dropColumn(['gateway_order_id', 'activity_payment_id', 'activity_at']);
        });
    }
};
