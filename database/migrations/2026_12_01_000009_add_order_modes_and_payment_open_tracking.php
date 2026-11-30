<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admin_orders', function (Blueprint $table): void {
            $table->string('order_mode', 16)->nullable();
        });
        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->unsignedTinyInteger('advance_percent')->nullable();
            $table->dateTime('opened_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->dropColumn(['advance_percent', 'opened_at']);
        });
        Schema::table('admin_orders', function (Blueprint $table): void {
            $table->dropColumn('order_mode');
        });
    }
};
