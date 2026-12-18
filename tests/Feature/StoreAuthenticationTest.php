<?php

use App\Models\Customer;
use App\Models\ItemDetail;
use App\Models\User;
use App\Services\OrderPaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['sanctum.stateful' => ['localhost:5173']]);
    $this->withHeader('Origin', 'http://localhost:5173')->withHeader('Referer', 'http://localhost:5173');
});

it('registers a customer with a hashed password and a real session without staff privileges', function (): void {
    $existing = Customer::factory()->create(['phone' => '9812345679', 'email' => 'existing@example.com']);
    $response = $this->postJson('/api/v1/store/auth/register', [
        'name' => 'New Shopper', 'email' => 'SHOPPER@example.com', 'phone' => '9812345678',
        'password' => 'safe-password', 'password_confirmation' => 'safe-password',
        'customer_type' => 'b2b', 'business_name' => 'Repair Shop', 'role' => 'admin',
        'customer_id' => $existing->id,
    ])->assertCreated()->assertJsonPath('customer.business_name', 'Repair Shop');
    $user = User::findOrFail($response->json('user.id'));
    expect($user->role)->toBe('customer');
    expect(Hash::check('safe-password', $user->password))->toBeTrue();
    expect($user->customer_id)->not->toBe($existing->id);
    $this->getJson('/api/v1/store/auth/me')->assertOk()->assertJsonPath('customer.id', $user->customer_id);
    $this->getJson('/api/v1/admin/orders/'.$user->customer_id)->assertForbidden();
    $this->postJson('/api/v1/store/auth/logout')->assertOk();
    Auth::forgetGuards();
    $this->getJson('/api/v1/store/auth/me')->assertUnauthorized();
    $this->postJson('/api/v1/store/auth/login', ['email' => $user->email, 'password' => 'incorrect'])->assertUnauthorized();
    $this->postJson('/api/v1/store/auth/login', ['email' => $user->email, 'password' => 'safe-password'])->assertOk();
    $this->getJson('/api/v1/store/auth/me')->assertOk()->assertJsonPath('user.id', $user->id);
});

it('rejects existing customer contacts independently before creating a login', function (): void {
    Customer::factory()->create(['phone' => '+91 98123 45678', 'email' => 'Shopper@example.com']);
    $data = [
        'name' => 'New Shopper', 'email' => 'new@example.com', 'phone' => '9812345679',
        'password' => 'safe-password', 'password_confirmation' => 'safe-password', 'customer_type' => 'b2c',
    ];
    foreach (['phone' => '9812345678', 'email' => 'SHOPPER@example.com'] as $key => $duplicate) {
        $this->postJson('/api/v1/store/auth/register', [$key => $duplicate] + $data)
            ->assertUnprocessable()->assertJsonValidationErrors([$key]);
    }
    $this->assertDatabaseCount('customers', 1);
    $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);
    $this->postJson('/api/v1/store/auth/register', ['phone' => '9812345678', 'email' => 'SHOPPER@example.com'] + $data)
        ->assertUnprocessable()
        ->assertJsonPath('errors.phone.0', Customer::DUPLICATE_MESSAGES['phone.unique'])
        ->assertJsonPath('errors.email.0', Customer::DUPLICATE_MESSAGES['email.unique']);
});

it('rejects guests before checkout and payment can run', function (): void {
    $this->postJson('/api/v1/store/checkout', [])->assertUnauthorized();
    $this->postJson('/api/v1/store/orders/1/payment')->assertUnauthorized();
    $this->getJson('/api/v1/store/orders')->assertUnauthorized();
    $this->assertDatabaseCount('admin_orders', 0);
});

it('validates registration and rejects duplicate email accounts', function (): void {
    User::factory()->create(['email' => 'used@example.com']);
    $this->postJson('/api/v1/store/auth/register', [
        'name' => 'Buyer', 'email' => 'used@example.com', 'phone' => '123',
        'password' => 'short', 'password_confirmation' => 'different', 'customer_type' => 'b2b',
    ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'phone', 'password', 'business_name']);
    $this->assertDatabaseCount('customers', 0);
});

it('blocks inactive users and customer profiles', function (): void {
    $customer = Customer::factory()->create();
    $user = User::factory()->create(['customer_id' => $customer->id, 'is_active' => false]);
    $this->postJson('/api/v1/store/auth/login', ['email' => $user->email, 'password' => 'password'])->assertForbidden();
    $user->forceFill(['is_active' => true])->save();
    $customer->update(['is_active' => false]);
    $this->postJson('/api/v1/store/auth/login', ['email' => $user->email, 'password' => 'password'])->assertForbidden();
    $this->actingAs($user)->postJson('/api/v1/store/checkout', [])->assertForbidden();
});

it('binds orders to the signed in user and prevents receipt payment and retry access by another buyer', function (): void {
    Queue::fake();
    $customer = Customer::factory()->create();
    $buyer = User::factory()->create(['is_active' => true, 'customer_id' => $customer->id]);
    $other = User::factory()->create(['is_active' => true, 'customer_id' => Customer::factory()->create()->id]);
    $item = ItemDetail::factory()->create(['quantity' => 3, 'sell_price' => '42.50', 'status' => true]);
    $payload = [
        'request_id' => Str::uuid()->toString(), 'order_mode' => 'buy_now', 'payment_preference' => 'online',
        'lines' => [['item_id' => $item->id, 'quantity' => 1, 'unit_price' => '42.50']],
        'user_id' => $other->id,
        'customer' => ['name' => 'Delivery Recipient', 'phone' => '9812345678', 'email' => 'recipient@example.com',
            'customer_type' => 'b2c', 'address_line1' => '12 Market Road', 'city' => 'Delhi', 'state' => 'Delhi', 'pincode' => '110001'],
    ];
    $receipt = $this->actingAs($buyer)->postJson('/api/v1/store/checkout', $payload)->assertOk();
    $this->assertDatabaseHas('admin_orders', ['id' => $receipt->json('order.id'), 'user_id' => $buyer->id, 'customer_id' => $customer->id]);
    $this->getJson('/api/v1/store/orders')->assertOk()->assertJsonCount(1, 'orders');
    $this->postJson('/api/v1/store/checkout', $payload)->assertOk()->assertJsonPath('order.id', $receipt->json('order.id'));
    $this->flushSession();
    $this->actingAs($other)->getJson('/api/v1/store/orders')->assertOk()->assertJsonCount(0, 'orders');
    $this->getJson($receipt->json('order.receipt_url'))->assertNotFound();
    $this->postJson($receipt->json('order.payment_url'))->assertNotFound();
    $this->postJson('/api/v1/store/checkout', $payload)->assertConflict();
    expect($item->refresh()->quantity)->toBe(2);
});

it('shares customer records and both website and sales orders with matching status and payments', function (): void {
    Queue::fake();
    $registration = $this->postJson('/api/v1/store/auth/register', [
        'name' => 'Shared Customer', 'email' => 'shared@example.com', 'phone' => '9876543210',
        'password' => 'safe-password', 'password_confirmation' => 'safe-password', 'customer_type' => 'b2c',
    ])->assertCreated();
    $buyer = User::findOrFail($registration->json('user.id'));
    $customerId = $registration->json('customer.id');
    $staff = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    $item = ItemDetail::factory()->create(['quantity' => 5, 'sell_price' => '42.50', 'status' => true]);
    $lines = [['item_id' => $item->id, 'quantity' => 1, 'unit_price' => '42.50']];
    $website = $this->actingAs($buyer)->postJson('/api/v1/store/checkout', [
        'request_id' => (string) Str::uuid(), 'order_mode' => 'buy_now', 'payment_preference' => 'cod',
        'lines' => $lines,
        'customer' => ['name' => 'Shared Customer', 'phone' => '9876543210', 'email' => 'shared@example.com',
            'customer_type' => 'b2c', 'address_line1' => '12 Market Road', 'city' => 'Delhi', 'state' => 'Delhi', 'pincode' => '110001'],
    ])->assertOk()->json('order');
    $adminUrl = '/api/v1/admin/orders/'.$customerId;
    $this->postJson('/api/v1/store/auth/logout')->assertOk();
    Auth::forgetGuards();
    $this->postJson('/api/v1/auth/login', ['email' => $staff->email, 'password' => 'password'])->assertOk();
    $this->getJson('/api/v1/admin/customers?search=shared@example.com')->assertOk()
        ->assertJsonPath('customers.0.id', $customerId)->assertJsonPath('customers.0.placed_orders_count', 1);
    $this->getJson($adminUrl)->assertOk()->assertJsonPath('orders.data.0.id', $website['id']);
    $sales = $this->postJson($adminUrl.'/checkout', [
        'request_id' => (string) Str::uuid(), 'item_id' => $item->id, 'lines' => $lines,
    ])->assertOk()->json('order');
    $this->assertDatabaseHas('admin_orders', ['id' => $sales['id'], 'user_id' => $staff->id, 'customer_id' => $customerId]);
    $this->assertDatabaseCount('customers', 1);
    $this->assertDatabaseCount('admin_orders', 2);
    $this->patchJson($adminUrl.'/'.$sales['id'].'/status', ['status' => 'processing'])->assertOk();
    $this->postJson($adminUrl.'/'.$sales['id'].'/payment/offline', ['method' => 'cash'])->assertOk();
    $adminOrder = $this->getJson($adminUrl)->assertOk()->json('orders.data.0');
    $this->putJson('/api/v1/admin/customers/'.$customerId, [
        'customer_type' => 'b2c', 'name' => 'Updated Customer', 'phone' => '9876543210', 'city' => 'Jaipur',
    ])->assertOk();
    $this->postJson('/api/v1/auth/logout')->assertOk();
    Auth::forgetGuards();
    $this->postJson('/api/v1/store/auth/login', ['email' => $buyer->email, 'password' => 'safe-password'])->assertOk();
    $this->getJson('/api/v1/store/auth/me')->assertOk()
        ->assertJsonPath('customer.name', 'Updated Customer')->assertJsonPath('customer.city', 'Jaipur');
    $history = $this->getJson('/api/v1/store/orders')->assertOk()->assertJsonCount(2, 'orders')
        ->assertJsonPath('orders.0.id', $sales['id'])->assertJsonPath('orders.1.id', $website['id']);
    $storeOrder = $history->json('orders.0');
    expect($storeOrder['status'])->toBe($adminOrder['status']);
    expect($storeOrder['paid_paise'])->toBe($adminOrder['payment']['paid_amount']);
    expect($storeOrder['balance_paise'])->toBe($adminOrder['payment']['balance_due']);
    expect($storeOrder['payment_status'])->toBe('paid');
    $this->getJson($storeOrder['receipt_url'])->assertOk()->assertJsonPath('order.id', $sales['id'])
        ->assertJsonPath('order.payment_details.can_pay', false);
    $this->postJson($storeOrder['payment_status_url'])->assertOk()->assertJsonPath('order.payment_status', 'paid');
    $this->partialMock(OrderPaymentService::class, function ($mock) use ($customerId, $sales): void {
        $mock->shouldReceive('prepare')->once()->with($customerId, $sales['id'])->andReturn(['status' => 'paid']);
    });
    $this->postJson($storeOrder['payment_url'])->assertOk()->assertJsonPath('payment.status', 'paid');
    $other = User::factory()->create(['is_active' => true, 'customer_id' => Customer::factory()->create()->id]);
    $this->postJson('/api/v1/store/auth/logout')->assertOk();
    Auth::forgetGuards();
    $this->actingAs($other)->getJson('/api/v1/store/orders')->assertOk()->assertJsonCount(0, 'orders');
    $this->getJson($storeOrder['receipt_url'])->assertNotFound();
    $this->postJson($storeOrder['payment_status_url'])->assertNotFound();
    $this->postJson($storeOrder['payment_url'])->assertNotFound();
    expect($item->refresh()->quantity)->toBe(3);
});
