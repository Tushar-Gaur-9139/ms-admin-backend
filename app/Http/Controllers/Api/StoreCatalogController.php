<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\ItemDetail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        $brands = Brand::query()
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'logo']);

        $heroId = DB::table('storefront_settings')->where('id', 1)->value('hero_item_id');

        return response()->json([
            'items' => $items,
            'brands' => $brands,
            'hero_item_id' => $heroId === null ? null : (int) $heroId,
        ], headers: ['Cache-Control' => 'no-store']);
    }

    public function quote(Request $request, int $itemId): JsonResponse
    {
        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:9999'],
        ]);

        $item = ItemDetail::query()
            ->where('status', true)
            ->whereHas('brand')->whereHas('product')->whereHas('model')
            ->find($itemId, ['id', 'name', 'sell_price', 'quantity']);

        if (! $item) {
            return response()->json([
                'message' => 'This product is no longer available.',
            ], 404, headers: ['Cache-Control' => 'no-store']);
        }

        $availableQuantity = max(0, (int) $item->quantity);
        $requestedQuantity = (int) $validated['quantity'];
        $inStock = $availableQuantity > 0;
        $quantity = $inStock ? min($requestedQuantity, $availableQuantity) : 1;
        $unitPaise = (int) round(((float) $item->sell_price) * 100);
        $totalPaise = $unitPaise * $quantity;

        return response()->json([
            'item_id' => (int) $item->id,
            'quantity' => $quantity,
            'available_quantity' => $availableQuantity,
            'unit_price' => $unitPaise / 100,
            'total_price' => $totalPaise / 100,
            'in_stock' => $inStock,
            'clamped' => $inStock && $requestedQuantity > $availableQuantity,
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
