<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveBrandRequest;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductModel;
use App\Models\User;
use App\Services\BrandService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminBrandController extends Controller
{
    private function authorizeRead(Request $request, bool $allowOrders = false): User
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
                || in_array('products.view', $user->permissionKeys(), true)
                || in_array('inventory.view', $user->permissionKeys(), true)
                || ($allowOrders && in_array('orders.view', $user->permissionKeys(), true)),
            403,
            'You do not have permission to view brands.'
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
            'Only administrators can manage brands.'
        );

        return $user;
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeRead($request, allowOrders: true);

        $brands = Brand::with('products')
            ->withCount(['products', 'models', 'items'])
            ->orderBy('name')
            ->get()
            ->map(fn (Brand $brand): array => $this->formatBrand($brand));
        $products = $brands->pluck('products')->flatten(1)->values();

        return response()->json([
            'brands' => $brands,
            'products' => $products,
            'total' => $brands->count(),
        ]);
    }

    public function store(SaveBrandRequest $request, BrandService $brands): JsonResponse
    {
        $brand = $brands->create($request->validated());

        return response()->json([
            'message' => 'Brand created successfully.',
            'brand' => $this->formatBrand($brand->load('products')->loadCount(['products', 'models', 'items'])),
        ], 201);
    }

    public function update(SaveBrandRequest $request, Brand $brand, BrandService $brands): JsonResponse
    {
        $brand = $brands->update($brand, $request->validated());

        return response()->json([
            'message' => 'Brand updated successfully.',
            'brand' => $this->formatBrand($brand->load('products')->loadCount(['products', 'models', 'items'])),
        ]);
    }

    public function showLogo(string $filename): StreamedResponse
    {
        $disk = Storage::disk('public');
        $path = 'brand-logos/' . $filename;
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, $filename, [
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, Brand $brand): JsonResponse
    {
        $this->authorizeWrite($request);

        DB::transaction(function () use ($brand): void {
            $brand = Brand::query()->lockForUpdate()->findOrFail($brand->id);
            $brand->items()->delete();
            $brand->models()->delete();
            $brand->products()->delete();
            $brand->delete();
        }, 3);

        return response()->json(['message' => 'Company and its inventory deleted successfully.']);
    }

    public function models(Request $request, Brand $brand): JsonResponse
    {
        $forOrder = $request->boolean('for_order');
        $this->authorizeRead($request, allowOrders: $forOrder);

        $data = $request->validate(['product_id' => [$forOrder ? 'required' : 'sometimes', 'integer']]);
        $query = $brand->models()->with('product')->whereHas('product');
        if ($forOrder) {
            $query->with(['items' => fn ($items) => $items
                ->where('status', 1)
                ->orderBy('name')
                ->select(['id', 'model_id', 'name', 'sku', 'img', 'sell_price', 'quantity'])]);
        }

        if (isset($data['product_id'])) {
            abort_unless($brand->products()->whereKey($data['product_id'])->exists(), 404);
            $query->where('product_id', $data['product_id']);
        }

        $models = $query->orderBy('product_id')->orderBy('model_number')->get()
            ->map(fn (ProductModel $model): array => $this->formatModel($model));

        return response()->json([
            'brand' => ['id' => $brand->id, 'name' => $brand->name],
            'models' => $models,
            'total' => $models->count(),
        ]);
    }

    public function modelRegistry(Request $request): JsonResponse
    {
        $this->authorizeRead($request);

        $models = ProductModel::query()->with(['brand:id,name', 'product'])
            ->whereHas('brand')->whereHas('product')
            ->orderBy('model_number')->orderBy('id')->get();

        return response()->json(['models' => $models]);
    }

    public function storeModel(Request $request, Brand $brand): JsonResponse
    {
        $this->authorizeWrite($request);

        $model = DB::transaction(function () use ($request, $brand): ProductModel {
            $brand = Brand::query()->lockForUpdate()->findOrFail($brand->id);
            $data = $this->validateModel($request, $brand->id);
            $brand->products()->lockForUpdate()->findOrFail($data['product_id']);

            return $brand->models()->create($data);
        }, 3);

        return response()->json([
            'message' => 'Model added successfully.',
            'model' => $this->formatModel($model->load('product')),
        ], 201);
    }

    public function updateModel(Request $request, ProductModel $model): JsonResponse
    {
        $this->authorizeWrite($request);

        $model = DB::transaction(function () use ($request, $model): ProductModel {
            $brand = Brand::query()->lockForUpdate()->findOrFail($model->brand_id);
            $model = $brand->models()->lockForUpdate()->findOrFail($model->id);
            $data = $this->validateModel($request, $brand->id, $model);

            if (isset($data['product_id']) && (int) $data['product_id'] !== (int) $model->product_id) {
                abort_if($model->items()->withTrashed()->exists(), 422, 'Cannot change the product while items are linked to this model.');
                $brand->products()->lockForUpdate()->findOrFail($data['product_id']);
            }

            $model->update($data);

            return $model;
        }, 3);

        return response()->json([
            'message' => 'Model updated successfully.',
            'model' => $this->formatModel($model->load('product')),
        ]);
    }

    public function destroyModel(Request $request, ProductModel $model): JsonResponse
    {
        $this->authorizeWrite($request);

        DB::transaction(function () use ($model): void {
            $brand = Brand::query()->lockForUpdate()->findOrFail($model->brand_id);
            $model = $brand->models()->lockForUpdate()->findOrFail($model->id);
            abort_if($model->items()->exists(), 422, 'Cannot delete model while items are linked to it.');
            $model->delete();
        }, 3);

        return response()->json(['message' => 'Model deleted successfully.']);
    }

    private function validateModel(Request $request, int $brandId, ?ProductModel $model = null): array
    {
        $presence = $model ? 'sometimes' : 'required';

        $data = $request->validate([
            'product_id' => [$presence, 'required', 'integer', Rule::exists('products', 'id')
                ->where('brand_id', $brandId)->withoutTrashed()],
            'model_number' => [$presence, 'required', 'string', 'max:100'],
        ]);

        $unique = Rule::unique('models', 'model_number')
            ->where('product_id', $data['product_id'] ?? $model?->product_id);

        if ($model) {
            $unique->ignore($model);
        }

        validator(
            ['model_number' => $data['model_number'] ?? $model?->model_number],
            ['model_number' => [$unique]],
        )->validate();

        return $data;
    }

    private function formatBrand(Brand $brand): array
    {
        $products = $brand->products->sortBy('name')->values()->map(
            fn (Product $product): array => $product->only(['id', 'brand_id', 'name', 'type', 'img']),
        );

        return [
            ...$brand->only(['id', 'name', 'logo', 'description', 'products_count', 'models_count', 'items_count']),
            'products' => $products,
            'created_at' => $brand->created_at?->toDateString(),
        ];
    }

    private function formatModel(ProductModel $model): array
    {
        $product = $model->product?->only(['id', 'brand_id', 'name', 'type', 'img']);

        return [
            ...$model->only(['id', 'brand_id', 'product_id', 'model_number']),
            'product' => $product,
            ...($model->relationLoaded('items') ? ['items' => $model->items] : []),
            'created_at' => $model->created_at?->toDateString(),
        ];
    }
}
