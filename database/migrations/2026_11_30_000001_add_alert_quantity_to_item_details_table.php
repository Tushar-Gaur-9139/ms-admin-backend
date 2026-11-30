<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('item_details', function (Blueprint $table): void {
            $table->unsignedInteger('alert_quantity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('item_details', function (Blueprint $table): void {
            $table->dropColumn('alert_quantity');
        });
    }
};
