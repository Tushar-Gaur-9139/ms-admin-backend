<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->foreignId('proof_verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('proof_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_payment_attempts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('proof_verified_by');
            $table->dropColumn('proof_verified_at');
        });
    }
};
