<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->string('mode', 8)->default('online');
            $table->string('method', 32)->nullable();
            $table->string('offline_reference', 100)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['mode', 'method', 'offline_reference'], 'order_payments_offline_receipt_unique');
        });
    }

    public function down(): void
    {
        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->dropUnique('order_payments_offline_receipt_unique');
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropColumn(['mode', 'method', 'offline_reference']);
        });
    }
};
