<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\ItemDetail;
use App\Models\Product;
use App\Models\ProductModel;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class InventorySeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $brand = Brand::withTrashed()->firstOrCreate(['name' => 'Sample Brand']);
            $product = Product::withTrashed()->firstOrCreate([
                'brand_id' => $brand->id,
                'name' => 'Air Conditioner',
                'type' => 'AC',
            ]);
            $model = ProductModel::withTrashed()->firstOrCreate(
                ['product_id' => $product->id, 'model_number' => 'SAMPLE-AC-01'],
                ['brand_id' => $brand->id],
            );

            ItemDetail::withTrashed()->firstOrCreate(
                ['sku' => 'SAMPLE-AC-FILTER'],
                [
                    'brand_id' => $model->brand_id,
                    'product_id' => $model->product_id,
                    'model_id' => $model->id,
                    'name' => 'Air Filter',
                ],
            );
        });
    }
}
