<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProductModel> */
class ProductModelFactory extends Factory
{
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'brand_id' => fn (array $attributes) => Product::query()->findOrFail($attributes['product_id'])->brand_id,
            'model_number' => fake()->unique()->bothify('MODEL-####-??'),
        ];
    }
}
