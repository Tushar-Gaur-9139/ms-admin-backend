<?php

use App\Jobs\SendBusinessAlert;
use App\Models\Brand;
use App\Models\ItemDetail;
use App\Models\Product;
use App\Models\ProductModel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
});

it('changes website visibility without changing stock or prices', function (): void {
    $item = ItemDetail::factory()->create(['status' => true, 'quantity' => 12, 'sell_price' => '200.00']);
    $url = '/api/v1/admin/inventory/'.$item->id;

    $this->putJson($url, ['status' => false])->assertOk()->assertJsonPath('item.status', false);
    $this->getJson('/api/v1/store/catalog')->assertOk()->assertJsonMissing(['id' => $item->id, 'name' => $item->name]);
    $this->getJson('/api/v1/admin/inventory')->assertOk()->assertJsonCount(1, 'items.data');
    $this->putJson($url, ['status' => true])->assertOk()->assertJsonPath('item.status', true);
    $this->getJson('/api/v1/store/catalog')->assertOk()->assertJsonPath('items.0.id', $item->id);
    expect($item->refresh()->quantity)->toBe(12);
    expect($item->sell_price)->toBe('200.00');
});

it('serves only active public catalogue fields to guests', function (): void {
    $item = ItemDetail::factory()->create(['status' => true, 'quantity' => 0]);
    $item->brand->update(['logo' => '/api/v1/brand-logos/example.png']);
    ItemDetail::factory()->create(['status' => false]);
    $deleted = ItemDetail::factory()->create(['status' => true]);
    $deleted->delete();
    auth()->forgetGuards();

    $this->getJson('/api/v1/store/catalog')->assertOk()
        ->assertJsonCount(1, 'items')->assertJsonPath('items.0.quantity', 0)
        ->assertJsonPath('items.0.brand.logo', '/api/v1/brand-logos/example.png')
        ->assertJsonMissingPath('items.0.buy_price')
        ->assertJsonMissingPath('items.0.alert_quantity');
});

it('rejects unauthorized website visibility updates', function (): void {
    $item = ItemDetail::factory()->create(['status' => true]);
    $this->actingAs(User::factory()->create(['role' => 'staff', 'is_active' => true]));
    $this->putJson('/api/v1/admin/inventory/'.$item->id, ['status' => false])->assertForbidden();
    expect($item->refresh()->status)->toBeTrue();
});

it('creates company-owned products and validates model numbers per product', function (): void {
    $brandId = $this->postJson('/api/v1/admin/brands', ['name' => 'Catalog Company'])
        ->assertCreated()->json('brand.id');

    $productId = $this->postJson('/api/v1/admin/inventory/products', [
        'brand_id' => $brandId,
        'name' => 'Room AC',
        'type' => 'AC',
    ])->assertCreated()->assertJsonPath('product.brand_id', $brandId)->json('product.id');

    $products = '/api/v1/admin/inventory/products';
    $this->putJson($products.'/'.$productId, ['name' => 'Air Conditioner', 'type' => 'AC'])
        ->assertOk()->assertJsonPath('product.name', 'Air Conditioner');
    $this->getJson($products)->assertOk()->assertJsonPath('products.0.brand.id', $brandId);

    $url = '/api/v1/admin/brands/'.$brandId.'/models';
    $model = ['product_id' => $productId, 'model_number' => 'AC-100'];
    $modelId = $this->postJson($url, $model)->assertCreated()->json('model.id');
    $this->postJson($url, $model)->assertUnprocessable()->assertJsonValidationErrors('model_number');
    $this->postJson($url, [...$model, 'product_id' => Product::factory()->create()->id])
        ->assertUnprocessable()->assertJsonValidationErrors('product_id');

    $otherProduct = Product::factory()->create(['brand_id' => $brandId]);
    $this->postJson($url, [...$model, 'product_id' => $otherProduct->id])->assertCreated();
    $this->getJson('/api/v1/admin/models')->assertOk()->assertJsonCount(2, 'models');

    $this->deleteJson($products.'/'.$productId)->assertUnprocessable();
    $this->deleteJson('/api/v1/admin/models/'.$modelId)->assertOk();
    $this->deleteJson($products.'/'.$productId)->assertOk();
    $this->assertSoftDeleted('products', ['id' => $productId]);
});

it('writes uploaded company logos to the logo field', function (): void {
    Storage::fake('public');
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
    $headers = ['Accept' => 'application/json'];

    $created = $this->post('/api/v1/admin/brands', [
        'name' => 'Uploaded Logo Company',
        'logo' => UploadedFile::fake()->createWithContent('logo.png', $png),
    ], $headers)->assertCreated();

    $id = $created->json('brand.id');
    $originalUrl = $created->json('brand.logo');
    Storage::disk('public')->assertExists('brand-logos/'.basename($originalUrl));
    expect($this->get($originalUrl)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->streamedContent())->toBe($png);

    $updatedUrl = $this->post('/api/v1/admin/brands/'.$id, [
        '_method' => 'PUT',
        'logo' => UploadedFile::fake()->createWithContent('replacement.png', $png),
    ], $headers)->assertOk()->json('brand.logo');

    expect($updatedUrl)->not->toBe($originalUrl);
    $this->assertDatabaseHas('brands', ['id' => $id, 'logo' => $updatedUrl]);
    Storage::disk('public')->assertExists('brand-logos/'.basename($updatedUrl));

    $this->post('/api/v1/admin/brands', [
        'name' => 'Invalid Logo Company',
        'logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
    ], $headers)->assertUnprocessable()->assertJsonValidationErrors('logo');
});

it('derives item ownership, filters stock, and rejects stale quantity updates', function (): void {
    $model = ProductModel::factory()->create();
    $otherBrand = Brand::factory()->create();
    $base = '/api/v1/admin/inventory';
    $data = [
        'model_id' => $model->id,
        'brand_id' => $otherBrand->id,
        'name' => 'Air Filter',
        'sku' => 'FILTER-1',
        'buy_price' => '30.25',
        'sell_price' => '50.00',
        'quantity' => 4,
    ];

    $itemId = $this->postJson($base, $data)->assertCreated()
        ->assertJsonPath('item.brand_id', $model->brand_id)
        ->assertJsonPath('item.product_id', $model->product_id)
        ->assertJsonPath('item.sell_price', '50.00')
        ->json('item.id');

    $this->postJson($base, $data)->assertUnprocessable()->assertJsonValidationErrors('sku');
    $this->getJson($base.'?search=FILTER-1&stock=in')
        ->assertOk()->assertJsonPath('items.data.0.id', $itemId);
    $this->patchJson($base.'/'.$itemId.'/stock', ['quantity' => 0, 'expected_quantity' => 4])
        ->assertOk()->assertJsonPath('item.quantity', 0);
    $this->patchJson($base.'/'.$itemId.'/stock', ['quantity' => 2, 'expected_quantity' => 4])->assertConflict();
    $this->getJson($base.'?stock=out')->assertOk()->assertJsonPath('items.data.0.id', $itemId);
    $this->deleteJson('/api/v1/admin/models/'.$model->id)->assertUnprocessable();
    $this->deleteJson($base.'/'.$itemId)->assertOk();
    $this->getJson($base.'/'.$itemId)->assertNotFound();
    $this->assertSoftDeleted('item_details', ['id' => $itemId]);
});

it('records stock receipts and makes retries idempotent', function (): void {
    $item = ItemDetail::factory()->create(['quantity' => 5]);
    $url = '/api/v1/admin/inventory/'.$item->id.'/movements';
    $receipt = ['type' => 'stock_in', 'quantity' => 15, 'request_id' => (string) Str::uuid()];

    $this->postJson($url, $receipt)->assertOk()->assertJsonPath('item.quantity', 20);
    $this->postJson($url, $receipt)->assertOk()->assertJsonPath('item.quantity', 20);
    $this->postJson($url, [...$receipt, 'quantity' => 16])->assertConflict();

    $this->assertDatabaseHas('inventory_movements', [...$receipt, 'item_id' => $item->id]);
    $this->assertDatabaseCount('inventory_movements', 1);
    $this->assertDatabaseHas('item_details', ['id' => $item->id, 'quantity' => 20]);
});

it('issues the last piece only once and records the job reference', function (): void {
    $item = ItemDetail::factory()->create(['quantity' => 1, 'status' => true]);
    $url = '/api/v1/admin/inventory/'.$item->id.'/movements';
    $issue = ['type' => 'issue', 'quantity' => 1, 'request_id' => (string) Str::uuid()];

    $this->postJson($url, $issue)->assertUnprocessable()->assertJsonValidationErrors('job_reference');
    $first = [...$issue, 'job_reference' => 'JOB-101'];
    $this->postJson($url, $first)->assertOk()->assertJsonPath('item.quantity', 0);
    $this->postJson($url, $first)->assertOk()->assertJsonPath('item.quantity', 0);

    $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
    $this->postJson($url, [...$issue, 'request_id' => (string) Str::uuid(), 'job_reference' => 'JOB-102'])
        ->assertConflict()->assertJsonPath('message', 'Insufficient stock. Available quantity: 0.');

    $this->assertDatabaseHas('inventory_movements', [...$first, 'item_id' => $item->id]);
    $this->assertDatabaseCount('inventory_movements', 1);
    $this->assertDatabaseHas('item_details', ['id' => $item->id, 'quantity' => 0]);
});

it('alerts once when stock reaches the configured threshold and re-arms after restocking', function (): void {
    Queue::fake();
    config(['business_alerts.admin_emails' => 'admin@example.com']);
    $item = ItemDetail::factory()->create(['quantity' => 4, 'status' => true]);
    $url = '/api/v1/admin/inventory/'.$item->id;

    $this->putJson($url, ['alert_quantity' => 3])->assertOk()->assertJsonPath('item.alert_quantity', 3);
    Queue::assertNothingPushed();

    $this->patchJson($url.'/stock', ['quantity' => 3])->assertOk();
    $issue = [
        'type' => 'issue',
        'quantity' => 1,
        'job_reference' => 'JOB-101',
        'request_id' => (string) Str::uuid(),
    ];
    $this->postJson($url.'/movements', $issue)->assertOk();
    Queue::assertPushed(SendBusinessAlert::class, 1);

    $this->postJson($url.'/movements', ['type' => 'stock_in', 'quantity' => 2, 'request_id' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('item.quantity', 4);
    $issue['request_id'] = (string) Str::uuid();
    $this->postJson($url.'/movements', $issue)->assertOk()->assertJsonPath('item.quantity', 3);
    Queue::assertPushed(SendBusinessAlert::class, 2);
});

it('exposes only active order items and soft deletes the company hierarchy', function (): void {
    $model = ProductModel::factory()->create();
    $secondProduct = Product::factory()->create(['brand_id' => $model->brand_id]);
    $secondModel = ProductModel::factory()->create(['product_id' => $secondProduct->id]);
    $active = ItemDetail::factory()->create(['model_id' => $model->id, 'sell_price' => '12.50', 'status' => 1]);
    $inactive = ItemDetail::factory()->create(['model_id' => $model->id, 'status' => 0]);
    $unrelated = ItemDetail::factory()->create();

    $this->getJson('/api/v1/admin/brands/'.$model->brand_id.'/models?for_order=1&product_id='.$model->product_id)
        ->assertOk()->assertJsonCount(1, 'models')->assertJsonCount(1, 'models.0.items')
        ->assertJsonPath('models.0.items.0.id', $active->id)
        ->assertJsonPath('models.0.items.0.sell_price', '12.50')
        ->assertJsonMissingPath('models.0.items.0.buy_price');

    $this->getJson('/api/v1/admin/brands/'.$model->brand_id.'/models?for_order=1')
        ->assertOk()->assertJsonCount(2, 'models')
        ->assertJsonPath('models.0.items.0.id', $active->id)
        ->assertJsonPath('models.1.id', $secondModel->id);

    $this->deleteJson('/api/v1/admin/brands/'.$model->brand_id)->assertOk();
    $this->assertSoftDeleted('brands', ['id' => $model->brand_id]);
    $this->assertSoftDeleted('products', ['id' => $model->product_id]);
    $this->assertSoftDeleted('models', ['id' => $model->id]);
    $this->assertSoftDeleted('item_details', ['id' => $active->id]);
    $this->assertSoftDeleted('item_details', ['id' => $inactive->id]);
    $this->assertDatabaseHas('item_details', ['id' => $unrelated->id, 'deleted_at' => null]);
});
