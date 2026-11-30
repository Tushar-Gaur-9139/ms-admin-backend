<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->uuid('installment_request_id')->nullable();
            $table->unique(['order_id', 'installment_request_id'], 'order_payment_installment_request_unique');
        });
    }

    public function down(): void
    {
        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->dropUnique('order_payment_installment_request_unique');
            $table->dropColumn('installment_request_id');
        });
    }
};
