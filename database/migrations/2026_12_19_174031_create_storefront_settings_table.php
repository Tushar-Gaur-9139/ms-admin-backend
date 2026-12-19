<?php

use App\Models\ItemDetail;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('storefront_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hero_item_id')->nullable()->constrained('item_details')->nullOnDelete();
            $table->timestamps();
        });

        $heroId = ItemDetail::query()->where('status', true)->where('quantity', '>', 0)
            ->whereNotNull('img')->where('img', '!=', '')
            ->whereHas('brand')->whereHas('product')->whereHas('model')
            ->orderBy('name')->orderBy('id')->value('id');

        DB::table('storefront_settings')->insert([
            'id' => 1, 'hero_item_id' => $heroId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('storefront_settings');
    }
};
