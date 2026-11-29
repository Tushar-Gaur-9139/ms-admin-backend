<?php

use App\Models\Customer;
use App\Models\ItemDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('persists quantity changes per staff member and customer', function (): void {
    $staff = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    $customer = Customer::factory()->create(['is_active' => true]);
    $otherCustomer = Customer::factory()->create(['is_active' => true]);
    $item = ItemDetail::factory()->create(['quantity' => 2]);
    $url = '/api/v1/admin/orders/'.$customer->id.'/cart';

    $this->actingAs($staff)->patchJson($url, ['item_id' => $item->id, 'change' => 1])->assertOk();
    $this->patchJson($url, ['item_id' => $item->id, 'change' => 1])->assertOk();
    $this->patchJson($url, ['item_id' => $item->id, 'change' => 1])->assertUnprocessable();
    $this->getJson($url)->assertOk()->assertJsonPath('lines.0.quantity', 2);
    $this->getJson('/api/v1/admin/orders/'.$otherCustomer->id.'/cart')->assertOk()->assertJsonCount(0, 'lines');

    $otherStaff = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    $this->actingAs($otherStaff)->getJson($url)->assertOk()->assertJsonCount(0, 'lines');
    $this->actingAs($staff)->deleteJson($url.'/'.$item->id)->assertOk()->assertJsonCount(0, 'lines');
    expect($item->refresh()->quantity)->toBe(2);
});

it('keeps the cart for buy now and places each checkout only once', function (): void {
    $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
    $customer = Customer::factory()->create(['is_active' => true, 'orders_count' => 18]);
    $item = ItemDetail::factory()->create(['quantity' => 4, 'sell_price' => '42.50']);
    $url = '/api/v1/admin/orders/'.$customer->id;
    $customersUrl = '/api/v1/admin/customers';
    $this->patchJson($url.'/cart', ['item_id' => $item->id, 'change' => 1])->assertOk();
    $this->getJson($customersUrl)->assertOk()->assertJsonPath('customers.0.placed_orders_count', 0);

    $line = ['item_id' => $item->id, 'quantity' => 1, 'unit_price' => '42.50'];
    $buyNow = ['request_id' => Str::uuid()->toString(), 'item_id' => $item->id, 'lines' => [$line]];
    $order = $this->postJson($url.'/checkout', $buyNow)->assertOk()->assertJsonCount(1, 'lines')->json('order.id');
    $this->postJson($url.'/checkout', $buyNow)->assertOk()->assertJsonPath('order.id', $order);
    $this->getJson($customersUrl)->assertOk()->assertJsonPath('customers.0.placed_orders_count', 1);
    expect($item->refresh()->quantity)->toBe(3);

    $checkout = ['request_id' => Str::uuid()->toString(), 'lines' => [$line]];
    $movementsUrl = '/api/v1/admin/inventory/'.$item->id.'/movements';
    $this->postJson($movementsUrl, [
        'type' => 'issue',
        'quantity' => 3,
        'job_reference' => 'JOB-101',
        'request_id' => Str::uuid()->toString(),
    ])->assertOk()->assertJsonPath('item.quantity', 0);
    $this->postJson($url.'/checkout', $checkout)->assertUnprocessable()->assertJsonValidationErrors('stock');
    $this->getJson($url.'/cart')->assertOk()->assertJsonPath('lines.0.quantity', 1);
    $this->postJson($movementsUrl, [
        'type' => 'stock_in',
        'quantity' => 3,
        'request_id' => Str::uuid()->toString(),
    ])->assertOk()->assertJsonPath('item.quantity', 3);
    $this->postJson($url.'/checkout', [...$checkout, 'lines' => [[...$line, 'unit_price' => '40.00']]])
        ->assertUnprocessable()->assertJsonValidationErrors('cart');
    expect($item->refresh()->quantity)->toBe(3);
    $this->postJson($url.'/checkout', $checkout)->assertOk()->assertJsonCount(0, 'lines');
    $this->getJson($customersUrl)->assertOk()->assertJsonPath('customers.0.placed_orders_count', 2);
    expect($item->refresh()->quantity)->toBe(2);
    $this->getJson($url)->assertOk()->assertJsonCount(2, 'orders.data');
    $this->assertDatabaseHas('admin_order_items', ['order_id' => $order, 'item_id' => $item->id, 'unit_price' => 42.50]);
});
