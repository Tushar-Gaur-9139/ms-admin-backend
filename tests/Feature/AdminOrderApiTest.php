<?php

use App\Jobs\SendBusinessAlert;
use App\Models\Customer;
use App\Models\ItemDetail;
use App\Models\Role;
use App\Models\User;
use App\Services\OrderPaymentService;
use App\Services\OrderTrackingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function storeCheckoutPayload(ItemDetail $item): array
{
    return [
        'request_id' => Str::uuid()->toString(), 'order_mode' => 'cart', 'payment_preference' => 'cod',
        'lines' => [['item_id' => $item->id, 'quantity' => 2, 'unit_price' => '42.50']],
        'customer' => [
            'name' => 'Store Customer', 'phone' => '9812345678', 'email' => 'store@example.com',
            'customer_type' => 'b2c', 'address_line1' => '12 Market Road',
            'city' => 'Delhi', 'state' => 'Delhi', 'pincode' => '110001',
        ],
    ];
}

it('places a website order once and exposes it to the admin order flow', function (): void {
    Queue::fake();
    $shopper = User::factory()->create(['is_active' => true, 'customer_id' => Customer::factory()->create()->id]);
    $this->actingAs($shopper);
    $item = ItemDetail::factory()->create(['quantity' => 3, 'sell_price' => '42.50', 'status' => true]);
    $payload = storeCheckoutPayload($item);
    $response = $this->postJson('/api/v1/store/checkout', $payload)->assertOk()
        ->assertJsonPath('order.total_paise', 8500)->assertJsonPath('order.payment_status', 'unpaid')
        ->assertJsonPath('order.source', 'website');
    $orderId = $response->json('order.id');
    $this->postJson('/api/v1/store/checkout', $payload)->assertOk()->assertJsonPath('order.id', $orderId);
    expect($item->refresh()->quantity)->toBe(1);
    $this->assertDatabaseCount('admin_orders', 1);
    $this->getJson($response->json('order.receipt_url'))->assertOk()->assertJsonPath('order.id', $orderId);
    $this->getJson('/api/v1/store/orders/'.$orderId)->assertForbidden();
    $this->postJson('/api/v1/store/orders/'.$orderId.'/payment')->assertForbidden();

    $customerId = DB::table('admin_orders')->where('id', $orderId)->value('customer_id');
    $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
    $this->getJson('/api/v1/admin/orders/'.$customerId)->assertOk()
        ->assertJsonPath('orders.data.0.id', $orderId)
        ->assertJsonPath('orders.data.0.delivery_address.address_line1', '12 Market Road');
    $this->patchJson('/api/v1/admin/orders/'.$customerId.'/'.$orderId.'/status', ['status' => 'processing'])->assertOk();
    $this->actingAs($shopper)->getJson($response->json('order.receipt_url'))->assertOk()->assertJsonPath('order.status', 'processing');
});

it('rejects changed checkout retries and prevents overselling between buyers', function (): void {
    Queue::fake();
    $shopper = User::factory()->create(['is_active' => true, 'customer_id' => Customer::factory()->create()->id]);
    $this->actingAs($shopper);
    $item = ItemDetail::factory()->create(['quantity' => 2, 'sell_price' => '42.50', 'status' => true]);
    $payload = storeCheckoutPayload($item);
    $this->postJson('/api/v1/store/checkout', $payload)->assertOk();
    $payload['lines'][0]['quantity'] = 1;
    $this->postJson('/api/v1/store/checkout', $payload)->assertConflict();
    $payload['request_id'] = Str::uuid()->toString();
    $this->postJson('/api/v1/store/checkout', $payload)->assertUnprocessable();
    $this->assertDatabaseCount('admin_orders', 1);
    expect($item->refresh()->quantity)->toBe(0);
});

it('rejects inactive parts and stale reviewed prices without creating orders', function (): void {
    Queue::fake();
    $shopper = User::factory()->create(['is_active' => true, 'customer_id' => Customer::factory()->create()->id]);
    $this->actingAs($shopper);
    $item = ItemDetail::factory()->create(['quantity' => 3, 'sell_price' => '42.50', 'status' => false]);
    $payload = storeCheckoutPayload($item);
    $this->postJson('/api/v1/store/checkout', $payload)->assertUnprocessable();
    $item->update(['status' => true, 'sell_price' => '50.00']);
    $this->postJson('/api/v1/store/checkout', $payload)->assertUnprocessable();
    $this->assertDatabaseCount('admin_orders', 0);
    $this->assertDatabaseCount('store_checkouts', 0);
    expect($item->refresh()->quantity)->toBe(3);
});

it('does not overwrite an existing customer profile from authenticated checkout', function (): void {
    Queue::fake();
    $shopper = User::factory()->create(['is_active' => true, 'customer_id' => Customer::factory()->create()->id]);
    $this->actingAs($shopper);
    $customer = Customer::factory()->create(['phone' => '9812345678', 'email' => 'store@example.com', 'name' => 'Original', 'is_active' => true]);
    $shopper->customer()->associate($customer);
    $shopper->save();
    $shopper->unsetRelation('customer');
    $item = ItemDetail::factory()->create(['quantity' => 3, 'sell_price' => '42.50', 'status' => true]);
    $this->postJson('/api/v1/store/checkout', storeCheckoutPayload($item))->assertOk();
    expect($customer->refresh()->name)->toBe('Original');
    $this->assertDatabaseHas('admin_orders', ['customer_id' => $customer->id, 'source' => 'website']);
});

it('keeps online orders unpaid and reuses the payment service through a private link', function (): void {
    Queue::fake();
    $shopper = User::factory()->create(['is_active' => true, 'customer_id' => Customer::factory()->create()->id]);
    $this->actingAs($shopper);
    $item = ItemDetail::factory()->create(['quantity' => 3, 'sell_price' => '42.50', 'status' => true]);
    $payload = storeCheckoutPayload($item);
    $payload['payment_preference'] = 'online';
    $response = $this->postJson('/api/v1/store/checkout', $payload)->assertOk()
        ->assertJsonPath('order.payment_status', 'unpaid')->assertJsonPath('order.paid_paise', 0)
        ->assertJsonPath('order.status', 'pending_payment');
    $orderId = $response->json('order.id');
    $customerId = DB::table('admin_orders')->where('id', $orderId)->value('customer_id');
    $this->partialMock(OrderPaymentService::class, function ($mock) use ($customerId, $orderId): void {
        $mock->shouldReceive('prepare')->once()->with($customerId, $orderId)
            ->andReturn(['status' => 'pending', 'share_url' => 'https://example.test/payment']);
    });
    $this->postJson($response->json('order.payment_url'))->assertOk()->assertJsonPath('payment.status', 'pending');
    $this->assertDatabaseCount('admin_orders', 1);
    expect($item->refresh()->quantity)->toBe(1);
});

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
    Queue::fake();
    config([
        'business_alerts.customer_email' => true,
        'business_alerts.admin_emails' => 'admin@example.com',
        'business_alerts.sales_emails' => 'sales@example.com,admin@example.com',
        'business_alerts.admin_whatsapp' => '+919000000001',
        'business_alerts.sales_whatsapp' => '+919000000002',
        'business_alerts.twilio.order_template' => 'order-template',
    ]);
    $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
    $customer = Customer::factory()->create(['is_active' => true, 'orders_count' => 18, 'email' => 'customer@example.com']);
    $item = ItemDetail::factory()->create(['name' => 'Blade <Standard>', 'quantity' => 4, 'sell_price' => '42.50']);
    $url = '/api/v1/admin/orders/'.$customer->id;
    $customersUrl = '/api/v1/admin/customers';
    $this->patchJson($url.'/cart', ['item_id' => $item->id, 'change' => 1])->assertOk();
    $this->getJson($customersUrl)->assertOk()->assertJsonPath('customers.0.placed_orders_count', 0);

    $line = ['item_id' => $item->id, 'quantity' => 1, 'unit_price' => '42.50'];
    $buyNow = ['request_id' => Str::uuid()->toString(), 'item_id' => $item->id, 'lines' => [$line]];
    $order = $this->postJson($url.'/checkout', $buyNow)->assertOk()->assertJsonCount(1, 'lines')->json('order.id');
    $this->postJson($url.'/checkout', $buyNow)->assertOk()->assertJsonPath('order.id', $order);
    Queue::assertPushed(SendBusinessAlert::class, 5);
    Queue::assertPushed(SendBusinessAlert::class, fn (SendBusinessAlert $job): bool => $job->recipient === 'customer@example.com' && $job->template === null);
    Queue::assertPushed(SendBusinessAlert::class, fn (SendBusinessAlert $job): bool => $job->recipient === '+919000000002' && $job->template === 'order-template');

    $emails = Mail::mailer('array')->getSymfonyTransport();
    Mail::setDefaultDriver('array');
    Queue::pushed(SendBusinessAlert::class, fn (SendBusinessAlert $job): bool => $job->template === null)
        ->each(fn (SendBusinessAlert $job) => $job->handle());
    expect($emails->messages())->toHaveCount(3);
    foreach ($emails->messages() as $sent) {
        $message = $sent->getOriginalMessage();
        $isCustomer = $message->getTo()[0]->getAddress() === 'customer@example.com';
        expect($message->getHtmlBody())
            ->toContain($isCustomer ? 'Your order is confirmed' : 'New order ready to process', 'Blade &lt;Standard&gt;', '₹42.50')
            ->and($message->getTextBody())->toContain('Blade <Standard>', '₹42.50');
        if ($isCustomer) {
            expect($message->getHtmlBody())->toContain('Track your order', '/track-order/'.$order.'?');
        } else {
            expect($message->getHtmlBody())->not->toContain('/track-order/');
        }
    }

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
    Queue::assertPushed(SendBusinessAlert::class, 5);
    expect($item->refresh()->quantity)->toBe(3);
    $this->postJson($url.'/checkout', $checkout)->assertOk()->assertJsonCount(0, 'lines');
    Queue::assertPushed(SendBusinessAlert::class, 10);
    $this->getJson($customersUrl)->assertOk()->assertJsonPath('customers.0.placed_orders_count', 2);
    expect($item->refresh()->quantity)->toBe(2);
    $this->getJson($url)->assertOk()->assertJsonCount(2, 'orders.data');
    $this->assertDatabaseHas('admin_order_items', ['order_id' => $order, 'item_id' => $item->id, 'unit_price' => 42.50]);
});

it('lets sales advance another staff members order and gives the customer a signed timeline', function (): void {
    Queue::fake();
    config(['business_alerts.customer_email' => true]);
    $staff = User::factory()->create(['role' => 'admin', 'is_active' => true]);
    Role::create(['name' => 'Sales', 'slug' => 'sales', 'permissions' => ['orders.view']]);
    $sales = User::factory()->create(['role' => 'sales', 'is_active' => true]);
    $customer = Customer::factory()->create(['email' => 'tracking@example.com', 'is_active' => true]);
    $otherCustomer = Customer::factory()->create();
    $item = ItemDetail::factory()->create(['name' => 'Blade Fan', 'sku' => 'FAN-42', 'quantity' => 2, 'sell_price' => '42.50']);
    $otherItem = ItemDetail::factory()->create(['name' => 'Fan Bracket', 'quantity' => 1, 'sell_price' => '10.00']);
    $ordersUrl = '/api/v1/admin/orders/'.$customer->id;

    $this->actingAs($staff)->patchJson($ordersUrl.'/cart', ['item_id' => $item->id, 'change' => 1])->assertOk();
    $this->patchJson($ordersUrl.'/cart', ['item_id' => $item->id, 'change' => 1])->assertOk();
    $this->patchJson($ordersUrl.'/cart', ['item_id' => $otherItem->id, 'change' => 1])->assertOk();
    $orderId = $this->actingAs($staff)->postJson($ordersUrl.'/checkout', [
        'request_id' => (string) Str::uuid(),
        'lines' => [
            ['item_id' => $item->id, 'quantity' => 2, 'unit_price' => '42.50'],
            ['item_id' => $otherItem->id, 'quantity' => 1, 'unit_price' => '10.00'],
        ],
    ])->assertOk()->json('order.id');
    $statusUrl = $ordersUrl.'/'.$orderId.'/status';

    $this->actingAs($sales)->getJson($ordersUrl)->assertOk()->assertJsonPath('orders.data.0.status', 'placed');
    $this->patchJson('/api/v1/admin/orders/'.$otherCustomer->id.'/'.$orderId.'/status', ['status' => 'processing'])->assertNotFound();
    $this->patchJson($statusUrl, ['status' => 'shipped'])->assertConflict();
    $this->patchJson($statusUrl, ['status' => 'processing'])->assertOk();
    $this->patchJson($statusUrl, ['status' => 'processing'])->assertOk();
    $this->patchJson($statusUrl, ['status' => 'packed'])->assertOk();
    $this->patchJson($statusUrl, ['status' => 'shipped', 'tracking_number' => 'MS1234'])->assertOk();
    $this->patchJson($statusUrl, ['status' => 'delivered'])->assertOk();

    $this->getJson($ordersUrl)->assertOk()
        ->assertJsonPath('orders.data.0.status', 'delivered')
        ->assertJsonPath('orders.data.0.next_status', null)
        ->assertJsonPath('orders.data.0.timeline.1.changed_by', $sales->name)
        ->assertJsonCount(5, 'orders.data.0.timeline');
    $this->assertDatabaseCount('admin_order_status_changes', 4);
    Queue::assertPushed(SendBusinessAlert::class, 5);

    $tracking = app(OrderTrackingService::class)->link($orderId);
    $this->get('/track-order/'.$orderId)->assertForbidden();
    $this->get($tracking.'&changed=1')->assertForbidden();
    $this->get($tracking)->assertOk()->assertSee('Delivered')->assertSee('MS1234')
        ->assertSee('2 parts · 3 pieces')->assertSee('Blade Fan')->assertSee('FAN-42')->assertSee('Fan Bracket')
        ->assertDontSee($sales->name);
    $this->travel(61)->days();
    $this->get($tracking)->assertForbidden();
});
