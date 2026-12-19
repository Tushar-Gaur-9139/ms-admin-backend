<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ItemDetail;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class StoreCatalogController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $items = ItemDetail::query()
            ->where('status', true)
            ->whereHas('brand')->whereHas('product')->whereHas('model')
            ->with(['brand:id,name,logo', 'product:id,name,type', 'model:id,model_number'])
            ->orderBy('name')->orderBy('id')
            ->get(['id', 'brand_id', 'product_id', 'model_id', 'name', 'sku', 'img', 'sell_price', 'quantity']);

        $heroId = DB::table('storefront_settings')->where('id', 1)->value('hero_item_id');

        return response()->json([
            'items' => $items,
            'hero_item_id' => $heroId === null ? null : (int) $heroId,
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
