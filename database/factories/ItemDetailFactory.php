<?php

namespace Database\Factories;

use App\Models\ItemDetail;
use App\Models\ProductModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ItemDetail> */
class ItemDetailFactory extends Factory
{
    public function definition(): array
    {
        return [
            'model_id' => ProductModel::factory(),
            'brand_id' => fn (array $attributes) => ProductModel::query()->findOrFail($attributes['model_id'])->brand_id,
            'product_id' => fn (array $attributes) => ProductModel::query()->findOrFail($attributes['model_id'])->product_id,
            'name' => fake()->words(3, true),
            'sku' => fake()->unique()->bothify('PART-####-??'),
        ];
    }
}
