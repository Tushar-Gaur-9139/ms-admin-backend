<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\ItemDetail;
use App\Models\Product;
use App\Models\ProductModel;
use App\Models\User;
use App\Services\InventoryStockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminInventoryController extends Controller
{
    use SavesCatalogImages;

    private const ITEM_RELATIONS = ['brand:id,name', 'product:id,name,type', 'model:id,model_number'];

    public function __construct(private InventoryStockService $stock) {}

    private function authorizeRead(Request $request): User
    {
        $user = $request->user();
        abort_unless(
            $user instanceof User && $user->is_active,
            401,
            'Unauthenticated.'
        );
        abort_unless(
            $user->isSuperAdmin()
                || $user->role === 'admin'
                || in_array('inventory.view', $user->permissionKeys(), true)
                || in_array('products.view', $user->permissionKeys(), true),
            403,
            'You do not have permission to view inventory.'
        );

        return $user;
    }

    private function authorizeWrite(Request $request): User
    {
        $user = $request->user();
        abort_unless(
            $user instanceof User && $user->is_active,
            401,
            'Unauthenticated.'
        );
        abort_unless(
            $user->isSuperAdmin() || $user->role === 'admin',
            403,
            'Only administrators can manage inventory.'
        );

        return $user;
    }

    public function products(Request $request): JsonResponse
    {
        $this->authorizeRead($request);

        return response()->json([
            'products' => Product::query()->with('brand:id,name')->whereHas('brand')->orderBy('name')->orderBy('id')->get(),
            'brands' => Brand::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        $data = $request->validate($this->productRules() + [
            'brand_id' => ['required', 'integer', Rule::exists('brands', 'id')->withoutTrashed()],
        ]);

        $product = $this->saveCatalogImage($data, function (array $fields): Product {
            $brand = Brand::query()->lockForUpdate()->findOrFail($fields['brand_id']);

            return $brand->products()->create($fields);
        }, imageColumn: 'img');

        return response()->json(['product' => $product->load('brand:id,name')], 201);
    }

    public function updateProduct(Request $request, Product $product): JsonResponse
    {
        $this->authorizeWrite($request);
        $data = $request->validate($this->productRules() + ['brand_id' => ['missing']]);

        $product = $this->saveCatalogImage($data, function (array $fields) use ($product): Product {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            $product->update($fields);

            return $product;
        }, imageColumn: 'img');

        return response()->json(['product' => $product->load('brand:id,name')]);
    }

    public function destroyProduct(Request $request, Product $product): JsonResponse
    {
        $this->authorizeWrite($request);

        DB::transaction(function () use ($product): void {
            $product = Product::query()->lockForUpdate()->findOrFail($product->id);
            abort_if(
                $product->models()->exists() || $product->items()->exists(),
                422,
                'Remove the linked models and spare parts before deleting this product.'
            );
            $product->delete();
        });

        return response()->json(['message' => 'Product deleted successfully.']);
    }

    private function productRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', 'string', 'max:50'],
            'img' => ['sometimes', 'nullable', 'string', 'max:255'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeRead($request);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:200'],
            'brand_id' => ['nullable', 'integer', 'min:1'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'stock' => ['nullable', Rule::in(['in', 'out'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $items = ItemDetail::query()
            ->whereHas('brand')->whereHas('product')->whereHas('model')
            ->when($filters['brand_id'] ?? null, fn ($query, $id) => $query->where('brand_id', $id))
            ->when($filters['product_id'] ?? null, fn ($query, $id) => $query->where('product_id', $id));

        if (filled($filters['search'] ?? null)) {
            $search = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['search']).'%';
            $items->where(fn ($query) => $query
                ->whereRaw("name LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("sku LIKE ? ESCAPE '!'", [$search])
                ->orWhereHas('model', fn ($model) => $model->whereRaw("model_number LIKE ? ESCAPE '!'", [$search])));
        }

        $stats = [
            'total_items' => (clone $items)->count(),
            'out_of_stock' => (clone $items)->where('quantity', 0)->count(),
        ];

        if (isset($filters['stock'])) {
            $items->where('quantity', $filters['stock'] === 'out' ? '=' : '>', 0);
        }

        $page = $items->with(self::ITEM_RELATIONS)
            ->orderBy('name')->orderBy('id')
            ->paginate($filters['per_page'] ?? 25);

        return response()->json([
            'items' => $page, 'stats' => $stats,
            'hero_item_id' => DB::table('storefront_settings')->where('id', 1)->value('hero_item_id'),
        ]);
    }

    public function setHero(Request $request, ItemDetail $item): JsonResponse
    {
        $this->authorizeWrite($request);

        DB::transaction(function () use ($item): void {
            DB::table('storefront_settings')->where('id', 1)->lockForUpdate()->first();
            $selected = ItemDetail::query()->where('status', true)
                ->whereNotNull('img')->where('img', '!=', '')
                ->whereHas('brand')->whereHas('product')->whereHas('model')
                ->lockForUpdate()->find($item->id);
            if (! $selected) {
                throw ValidationException::withMessages([
                    'item' => 'Choose an active spare part with a product image.',
                ]);
            }

            DB::table('storefront_settings')->where('id', 1)->update([
                'hero_item_id' => $selected->id, 'updated_at' => now(),
            ]);
        });

        return response()->json(['hero_item_id' => $item->id]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);
        $data = $this->validateItem($request);

        $item = $this->saveCatalogImage($data, function (array $fields): ItemDetail {
            $classification = $this->itemClassification($fields['model_id']);

            $item = ItemDetail::create([...$fields, ...$classification])->refresh();
            $this->stock->notifyIfNewlyLow($item);

            return $item;
        }, imageColumn: 'img');

        return response()->json(['item' => $item->refresh()->load(self::ITEM_RELATIONS)], 201);
    }

    public function show(Request $request, ItemDetail $item): JsonResponse
    {
        $this->authorizeRead($request);

        return response()->json(['item' => $item->load(self::ITEM_RELATIONS)]);
    }

    public function update(Request $request, ItemDetail $item): JsonResponse
    {
        $this->authorizeWrite($request);
        $data = $this->validateItem($request, $item);

        $updated = $this->saveCatalogImage($data, function (array $fields) use ($item): ItemDetail {
            $classification = isset($fields['model_id']) ? $this->itemClassification($fields['model_id']) : [];
            $locked = ItemDetail::query()->lockForUpdate()->findOrFail($item->id);
            $wasLow = $this->stock->isLow($locked);
            $locked->update([...$fields, ...$classification]);
            $this->stock->notifyIfNewlyLow($locked, $wasLow);

            return $locked;
        }, imageColumn: 'img');

        return response()->json(['item' => $updated->load(self::ITEM_RELATIONS)]);
    }

    public function updateStock(Request $request, ItemDetail $item): JsonResponse
    {
        $this->authorizeWrite($request);
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:'.InventoryStockService::QUANTITY_LIMIT],
            'expected_quantity' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.InventoryStockService::QUANTITY_LIMIT],
        ]);

        $updated = DB::transaction(function () use ($data, $item): ItemDetail {
            $locked = ItemDetail::query()->lockForUpdate()->findOrFail($item->id);
            abort_if(
                isset($data['expected_quantity']) && $locked->quantity !== (int) $data['expected_quantity'],
                409,
                'Stock changed since you opened this item. Reload the list and try again.'
            );
            $wasLow = $this->stock->isLow($locked);
            $locked->update(['quantity' => $data['quantity']]);
            $this->stock->notifyIfNewlyLow($locked, $wasLow);

            return $locked;
        });

        return response()->json(['item' => $updated->load(self::ITEM_RELATIONS)]);
    }

    public function recordMovement(Request $request, ItemDetail $item): JsonResponse
    {
        $user = $this->authorizeWrite($request);
        $data = $request->validate([
            'type' => ['required', Rule::in(['stock_in', 'issue'])],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.InventoryStockService::QUANTITY_LIMIT],
            'job_reference' => ['exclude_unless:type,issue', 'required', 'string', 'max:100'],
            'request_id' => ['required', 'uuid'],
        ]);
        $quantity = (int) $data['quantity'];
        $jobReference = $data['job_reference'] ?? null;
        $requestId = strtolower($data['request_id']);

        $updated = DB::transaction(function () use ($item, $user, $data, $quantity, $jobReference, $requestId): ItemDetail {
            $locked = ItemDetail::query()->lockForUpdate()->findOrFail($item->id);
            $movements = DB::table('inventory_movements');
            $previous = (clone $movements)->where('item_id', $locked->id)->where('request_id', $requestId)->first();

            if ($previous) {
                abort_unless(
                    (int) $previous->user_id === (int) $user->id
                        && $previous->type === $data['type']
                        && (int) $previous->quantity === $quantity
                        && $previous->job_reference === $jobReference,
                    409,
                    'This request ID was already used for a different stock movement.'
                );

                return $locked;
            }

            if ($data['type'] === 'issue') {
                abort_unless($locked->status, 409, 'Only active spare parts can be issued.');
                abort_unless($this->stock->deduct($locked->id, $quantity), 409, 'Insufficient stock. Available quantity: '.$locked->quantity.'.');
            } else {
                abort_unless($this->stock->receive($locked->id, $quantity), 409, 'This receipt would exceed the stock limit.');
            }

            $movements->insert([
                'item_id' => $locked->id,
                'user_id' => $user->id,
                'request_id' => $requestId,
                'type' => $data['type'],
                'quantity' => $quantity,
                'job_reference' => $jobReference,
            ]);

            return $locked->refresh();
        }, 3);

        return response()->json(['item' => $updated->load(self::ITEM_RELATIONS)]);
    }

    public function destroy(Request $request, ItemDetail $item): JsonResponse
    {
        $this->authorizeWrite($request);
        $item->delete();

        return response()->json(['message' => 'Spare part deleted successfully.']);
    }

    private function validateItem(Request $request, ?ItemDetail $item = null): array
    {
        $presence = $item ? 'sometimes' : 'required';
        $uniqueSku = Rule::unique('item_details', 'sku');
        if ($item) {
            $uniqueSku->ignore($item);
        }

        return $request->validate([
            'model_id' => [$presence, 'required', 'integer', Rule::exists('models', 'id')->withoutTrashed()],
            'name' => [$presence, 'required', 'string', 'max:200'],
            'sku' => ['nullable', 'string', 'max:100', $uniqueSku],
            'img' => ['nullable', 'string', 'max:255'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'buy_price' => ['sometimes', 'required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'sell_price' => ['sometimes', 'required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
            'quantity' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.InventoryStockService::QUANTITY_LIMIT],
            'alert_quantity' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.InventoryStockService::QUANTITY_LIMIT],
            'status' => ['sometimes', 'required', 'boolean'],
        ]);
    }

    private function itemClassification(int $modelId): array
    {
        $candidate = ProductModel::query()->findOrFail($modelId);
        $brand = Brand::query()->lockForUpdate()->find($candidate->brand_id);
        $product = Product::query()->lockForUpdate()->find($candidate->product_id);
        $model = ProductModel::query()->lockForUpdate()->find($modelId);

        if (! $brand || ! $product || ! $model || (string) $product->brand_id !== (string) $brand->id
            || (string) $model->brand_id !== (string) $brand->id || (string) $model->product_id !== (string) $product->id) {
            throw ValidationException::withMessages(['model_id' => 'Choose a model that belongs to an available product and company.']);
        }

        return ['brand_id' => $brand->id, 'product_id' => $product->id, 'model_id' => $model->id];
    }
}
