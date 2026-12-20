<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_cart_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('customer_id')->nullable()->change();
            $table->string('guest_token', 80)->nullable()->after('customer_id')->index();
            $table->unique(['guest_token', 'item_detail_id'], 'customer_cart_guest_item_unique');
        });
    }

    public function down(): void
    {
        Schema::table('customer_cart_items', function (Blueprint $table): void {
            $table->dropUnique('customer_cart_guest_item_unique');
            $table->dropColumn('guest_token');
            $table->unsignedBigInteger('customer_id')->nullable(false)->change();
        });
    }
};
