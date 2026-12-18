<?php

use App\Models\Customer;
use App\Models\ItemDetail;
use App\Models\User;
use App\Services\OrderPaymentService;
use App\Services\OrderTrackingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'payments.default' => 'razorpay',
        'payments.razorpay.key_id' => 'test-key',
        'payments.razorpay.key_secret' => 'test-secret',
        'payments.razorpay.webhook_secret' => 'webhook-secret',
    ]);
    $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
    $customer = Customer::factory()->create(['is_active' => true]);
    $item = ItemDetail::factory()->create(['quantity' => 2, 'sell_price' => '42.50']);
    $this->ordersUrl = '/api/v1/admin/orders/'.$customer->id;
    $this->orderId = $this->postJson($this->ordersUrl.'/checkout', [
        'request_id' => (string) Str::uuid(),
        'item_id' => $item->id,
        'lines' => [['item_id' => $item->id, 'quantity' => 1, 'unit_price' => '42.50']],
    ])->assertOk()->json('order.id');
    $this->paymentUrl = $this->ordersUrl.'/'.$this->orderId.'/payment';
    $this->link = [
        'id' => 'plink_123',
        'short_url' => 'https://rzp.io/i/test',
        'status' => 'created',
        'amount' => 4250,
        'currency' => 'INR',
        'order_id' => 'order_123',
    ];
    $this->sendWebhook = function (string $event, array $payload, string $eventId, ?string $secret = 'webhook-secret', ?int $timestamp = null) {
        $body = json_encode(['event' => $event, 'payload' => $payload, 'created_at' => $timestamp ?? now()->timestamp], JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/v1/payments/webhooks/razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, $secret ?? ''),
            'HTTP_X_RAZORPAY_EVENT_ID' => $eventId,
        ], $body);
    };
});

it('recovers the same provider reference after a timed out creation', function (): void {
    $link = $this->link;
    Http::fake(function (Request $request) use (&$link) {
        if ($request->method() === 'POST') {
            expect($request['amount'])->toBe(4250)
                ->and($request['currency'])->toBe('INR')
                ->and($request['accept_partial'])->toBeFalse();
            $link['reference_id'] = $request['reference_id'];

            return Http::failedConnection();
        }

        return Http::response(['payment_links' => isset($link['reference_id']) ? [$link] : []]);
    });

    $this->postJson($this->paymentUrl, ['amount' => 1])->assertStatus(502);
    $this->postJson($this->paymentUrl)->assertOk()
        ->assertJsonPath('payment.status', 'pending')->assertJsonPath('payment.amount', 4250);
    $this->assertDatabaseCount('order_payment_attempts', 1);
    $this->assertDatabaseHas('order_payment_attempts', ['reference' => $link['reference_id'], 'gateway_link_id' => 'plink_123']);
    Http::assertSentCount(3);
    $this->get(app(OrderTrackingService::class)->link($this->orderId))->assertOk()->assertSee('/pay-order/');
});

it('authenticates payment events and keeps captured and refunded states monotonic', function (): void {
    $this->travelTo(Carbon::parse('2026-12-01 19:45:00', 'UTC'));
    Http::fake(function (Request $request) {
        return $request->method() === 'POST'
            ? Http::response([...$this->link, 'reference_id' => $request['reference_id']])
            : Http::response(['payment_links' => []]);
    });
    $this->postJson($this->paymentUrl)->assertOk();
    $reference = DB::table('order_payment_attempts')->value('reference');
    $confirmedAt = Carbon::parse('2026-12-01 18:45:00', 'UTC');
    $link = [...$this->link, 'reference_id' => $reference, 'status' => 'paid', 'amount_paid' => 4250, 'updated_at' => $confirmedAt->timestamp];
    $payment = ['id' => 'pay_123', 'order_id' => 'order_123', 'amount' => 4250, 'currency' => 'INR', 'captured' => true, 'status' => 'captured', 'amount_refunded' => 0, 'method' => 'upi'];
    $payload = ['payment_link' => ['entity' => $link], 'payment' => ['entity' => $payment]];
    $sendWebhook = $this->sendWebhook;

    $sendWebhook('payment_link.paid', $payload, 'signed-incorrectly', 'wrong-secret')->assertForbidden();
    $sendWebhook('payment_link.paid', [...$payload, 'payment' => ['entity' => [...$payment, 'currency' => 'USD']]], 'wrong-currency')->assertUnprocessable();
    $this->assertDatabaseHas('order_payment_attempts', ['status' => 'pending']);
    $sendWebhook('payment_link.paid', $payload, 'paid-1', timestamp: $confirmedAt->timestamp)->assertNoContent();
    $sendWebhook('payment_link.paid', $payload, 'paid-1')->assertNoContent();
    $this->assertDatabaseCount('order_payment_events', 2);
    $this->getJson($this->ordersUrl)->assertOk()
        ->assertJsonPath('orders.data.0.payment.receipts.0.confirmed_at', '2026-12-01T18:45:00.000000Z')
        ->assertJsonPath('orders.data.0.payment.receipts.0.confirmation_time_source', 'gateway')
        ->assertJsonPath('orders.data.0.payment.history.0.events.0.at', '2026-12-01T18:45:00.000000Z')
        ->assertJsonPath('orders.data.0.payment.history.0.events.0.received_at', '2026-12-01T19:45:00.000000Z');
    $this->get(app(OrderTrackingService::class)->link($this->orderId))->assertOk()->assertSee('02 Dec 2026, 12:15:00 AM IST');
    $sendWebhook('payment_link.expired', ['payment_link' => ['entity' => [...$link, 'status' => 'expired']]], 'late-expiry')->assertNoContent();

    $refund = ['payment_id' => 'pay_123', 'currency' => 'INR', 'amount' => 3750, 'id' => 'rfnd_full'];
    $sendWebhook('refund.created', ['payment' => ['entity' => $payment], 'refund' => ['entity' => $refund]], 'refund-pending')->assertNoContent();
    $this->getJson($this->ordersUrl)->assertOk()->assertJsonPath('orders.data.0.payment.refunds.0.status', 'pending');
    $sendWebhook('refund.failed', ['payment' => ['entity' => $payment], 'refund' => ['entity' => $refund]], 'refund-failed')->assertNoContent();
    $this->getJson($this->ordersUrl)->assertOk()->assertJsonPath('orders.data.0.payment.status', 'paid')
        ->assertJsonPath('orders.data.0.payment.refunds.0.status', 'failed');

    $sendWebhook('refund.processed', [
        'payment' => ['entity' => [...$payment, 'amount_refunded' => 4250]],
        'refund' => ['entity' => $refund],
    ], 'refund-full')->assertNoContent();
    $sendWebhook('refund.processed', [
        'payment' => ['entity' => [...$payment, 'amount_refunded' => 500]],
        'refund' => ['entity' => [...$refund, 'id' => 'rfnd_old', 'amount' => 500]],
    ], 'refund-old')->assertNoContent();
    $sendWebhook('refund.created', ['payment' => ['entity' => $payment], 'refund' => ['entity' => $refund]], 'refund-late')->assertNoContent();
    $this->getJson($this->ordersUrl)->assertOk()
        ->assertJsonPath('orders.data.0.payment.status', 'refunded')
        ->assertJsonPath('orders.data.0.payment.mode', 'online')
        ->assertJsonPath('orders.data.0.payment.method', 'upi')
        ->assertJsonPath('orders.data.0.payment.refunded_amount', 4250)
        ->assertJsonPath('orders.data.0.payment.checkout_url', null)
        ->assertJsonPath('orders.data.0.payment.history.0.events.0.applied', false)
        ->assertJsonPath('orders.data.0.status', 'placed');
});

it('tracks authorization and failure on the same link and ignores stale payment events', function (): void {
    $link = $this->link;
    Http::fake(function (Request $request) use (&$link) {
        if ($request->method() === 'POST') {
            $link['reference_id'] = $request['reference_id'];

            return Http::response([...$link, 'order_id' => null]);
        }

        return Http::response(['payment_links' => isset($link['reference_id']) ? [$link] : []]);
    });
    $this->postJson($this->paymentUrl)->assertOk()->assertJsonPath('payment.status', 'pending');
    $sendWebhook = $this->sendWebhook;
    $payment = ['id' => 'pay_001', 'order_id' => 'order_123', 'amount' => 4250, 'currency' => 'INR'];
    $authorized = ['payment' => ['entity' => [...$payment, 'status' => 'authorized']]];
    $failed = ['payment' => ['entity' => [...$payment, 'status' => 'failed']]];

    $sendWebhook('payment.authorized', $authorized, 'authorized-1', timestamp: 100)->assertNoContent();
    $this->getJson($this->ordersUrl)->assertOk()->assertJsonPath('orders.data.0.payment.status', 'processing')
        ->assertJsonPath('orders.data.0.payment.checkout_url', null);
    $sendWebhook('payment.failed', $failed, 'failed-1', timestamp: 101)->assertNoContent();
    $sendWebhook('payment.failed', $failed, 'failed-1', timestamp: 101)->assertNoContent();
    $sendWebhook('payment.authorized', $authorized, 'late-authorization', timestamp: 100)->assertNoContent();
    $this->getJson($this->ordersUrl)->assertOk()->assertJsonPath('orders.data.0.payment.status', 'failed')
        ->assertJsonPath('orders.data.0.payment.checkout_url', 'https://rzp.io/i/test')
        ->assertJsonPath('orders.data.0.payment.history.0.events.0.applied', false);
    $this->assertDatabaseCount('order_payment_events', 4);
    $this->assertDatabaseCount('order_payment_attempts', 1);

    $captured = [...$payment, 'id' => 'pay_002', 'status' => 'captured', 'captured' => true];
    $sendWebhook('payment_link.paid', [
        'payment_link' => ['entity' => [...$link, 'status' => 'paid', 'amount_paid' => 4250]],
        'payment' => ['entity' => $captured],
    ], 'paid-retry')->assertNoContent();
    $sendWebhook('payment.failed', $failed, 'failed-late', timestamp: 102)->assertNoContent();
    $this->getJson($this->ordersUrl)->assertOk()->assertJsonPath('orders.data.0.payment.status', 'paid')
        ->assertJsonPath('orders.data.0.payment.payment_reference', 'pay_002')
        ->assertJsonPath('orders.data.0.payment.checkout_url', null);
});

it('refreshes a known gateway link and replaces it only after the provider reports expiry', function (): void {
    $link = $this->link;
    $creates = 0;
    Http::fake(function (Request $request) use (&$link, &$creates) {
        if ($request->method() === 'POST') {
            $creates++;
            $link['reference_id'] = $request['reference_id'];
            $link['id'] = 'plink_'.$creates;
            $link['order_id'] = 'order_'.$creates;
            $link['status'] = 'created';

            return Http::response($link);
        }

        return Http::response(str_contains($request->url(), '/payment_links/plink_') ? $link : ['payment_links' => []]);
    });

    $this->postJson($this->paymentUrl)->assertOk()->assertJsonPath('payment.status', 'pending');
    $this->postJson($this->paymentUrl.'/offline', ['method' => 'cash'])->assertConflict();
    $this->postJson($this->paymentUrl)->assertOk()->assertJsonPath('payment.status', 'pending');
    expect($creates)->toBe(1);

    $link['status'] = 'expired';
    $this->postJson($this->paymentUrl)->assertOk()->assertJsonPath('payment.status', 'expired');
    $this->postJson($this->paymentUrl)->assertOk()->assertJsonPath('payment.status', 'pending');
    expect($creates)->toBe(2);
    $this->assertDatabaseCount('order_payment_attempts', 2);
});

it('records the full offline payment once with staff audit and keeps receipt references private', function (): void {
    Http::fake();
    config(['payments.default' => null]);
    $offlineUrl = $this->paymentUrl.'/offline';
    $staff = auth()->user();
    $this->postJson($offlineUrl, ['method' => 'upi'])->assertUnprocessable()->assertJsonValidationErrors('reference');

    $receipt = ['method' => 'upi', 'reference' => 'bank-receipt-123', 'amount' => 1];
    $this->postJson($offlineUrl, $receipt)->assertOk()
        ->assertJsonPath('payment.mode', 'offline')
        ->assertJsonPath('payment.method', 'upi')
        ->assertJsonPath('payment.amount', 4250)
        ->assertJsonPath('payment.status', 'paid');
    $this->postJson($offlineUrl, [...$receipt, 'reference' => 'BANK-RECEIPT-123'])->assertOk();
    $this->postJson($offlineUrl, ['method' => 'cash'])->assertConflict();
    $this->postJson($this->paymentUrl)->assertOk()->assertJsonPath('payment.mode', 'offline');

    $item = ItemDetail::factory()->create(['quantity' => 1, 'sell_price' => '42.50']);
    $secondOrderId = $this->postJson($this->ordersUrl.'/checkout', [
        'request_id' => (string) Str::uuid(),
        'item_id' => $item->id,
        'lines' => [['item_id' => $item->id, 'quantity' => 1, 'unit_price' => '42.50']],
    ])->assertOk()->json('order.id');
    $this->postJson($this->ordersUrl.'/'.$secondOrderId.'/payment/offline', $receipt)->assertConflict();
    $this->assertDatabaseCount('order_payment_attempts', 1);
    $this->assertDatabaseCount('order_payment_events', 1);
    $this->getJson($this->ordersUrl)->assertOk()
        ->assertJsonPath('orders.data.1.payment.offline_reference', 'BANK-RECEIPT-123')
        ->assertJsonPath('orders.data.1.payment.recorded_by', $staff->name);
    $this->get(app(OrderTrackingService::class)->link($this->orderId))->assertOk()
        ->assertSee('Offline')->assertDontSee('BANK-RECEIPT-123');
    Http::assertNothingSent();
});

it('tracks mixed installments with distinct receipts and prevents duplicate or excess collection', function (): void {
    $link = $this->link;
    Http::fake(function (Request $request) use (&$link) {
        if ($request->method() === 'POST') {
            $link['reference_id'] = $request['reference_id'];
            $link['amount'] = $request['amount'];

            return Http::response($link);
        }

        return Http::response(['payment_links' => []]);
    });
    $offlineUrl = $this->paymentUrl.'/offline';
    $first = ['method' => 'cash', 'amount_paise' => 1000, 'request_id' => (string) Str::uuid()];
    $firstId = $this->postJson($offlineUrl, $first)->assertOk()->json('payment.tracking_id');
    $this->postJson($offlineUrl, $first)->assertOk()->assertJsonPath('payment.tracking_id', $firstId);
    $this->postJson($offlineUrl, [...$first, 'amount_paise' => 2000])->assertConflict();
    $this->getJson($this->ordersUrl)->assertOk()
        ->assertJsonPath('orders.data.0.payment.status', 'partially_paid')
        ->assertJsonPath('orders.data.0.payment.paid_amount', 1000)
        ->assertJsonPath('orders.data.0.payment.balance_due', 3250);

    $online = ['amount_paise' => 2000, 'request_id' => (string) Str::uuid()];
    $onlineId = $this->postJson($this->paymentUrl, $online)->assertOk()->json('payment.tracking_id');
    $this->postJson($offlineUrl, [...$first, 'request_id' => (string) Str::uuid()])->assertConflict();
    $sendWebhook = $this->sendWebhook;
    $sendWebhook('payment_link.paid', [
        'payment_link' => ['entity' => [...$link, 'status' => 'paid', 'amount_paid' => 2000]],
        'payment' => ['entity' => ['id' => 'pay_installment', 'order_id' => 'order_123', 'amount' => 2000, 'currency' => 'INR', 'captured' => true, 'status' => 'captured', 'method' => 'upi']],
    ], 'paid-installment')->assertNoContent();
    $this->postJson($this->paymentUrl, $online)->assertOk()->assertJsonPath('payment.tracking_id', $onlineId);
    $this->getJson($this->ordersUrl)->assertOk()
        ->assertJsonPath('orders.data.0.payment.balance_due', 1250)
        ->assertJsonPath('orders.data.0.payment.receipts.0.method', 'upi')
        ->assertJsonPath('orders.data.0.payment.receipts.0.gateway_reference', 'pay_installment');

    $last = ['method' => 'cash', 'amount_paise' => 1250, 'request_id' => (string) Str::uuid()];
    $this->postJson($offlineUrl, [...$last, 'amount_paise' => 1251])->assertUnprocessable();
    $lastId = $this->postJson($offlineUrl, $last)->assertOk()->json('payment.tracking_id');
    expect(array_unique([$firstId, $onlineId, $lastId]))->toHaveCount(3);
    $this->getJson($this->ordersUrl)->assertOk()
        ->assertJsonPath('orders.data.0.payment.status', 'paid')
        ->assertJsonPath('orders.data.0.payment.paid_amount', 4250)
        ->assertJsonPath('orders.data.0.payment.balance_due', 0)
        ->assertJsonCount(3, 'orders.data.0.payment.receipts');
    $this->get(app(OrderTrackingService::class)->link($this->orderId))->assertOk()
        ->assertSee('Payment receipts')->assertSee($firstId)->assertSee($onlineId)->assertSee($lastId);
    $this->assertDatabaseCount('order_payment_attempts', 3);
});

it('verifies staff payment proof against a captured gateway payment for the same installment', function (): void {
    $link = $this->link;
    $captured = false;
    $belongsToInstallment = false;
    Http::fake(function (Request $request) use (&$link, &$captured, &$belongsToInstallment) {
        if ($request->method() === 'POST') {
            $link['reference_id'] = $request['reference_id'];

            return Http::response($link);
        }
        if (str_contains($request->url(), '/payments/pay_proof')) {
            return Http::response([
                'id' => 'pay_proof',
                'order_id' => 'order_123',
                'currency' => 'INR',
                'amount' => 4250,
                'captured' => $captured,
                'status' => $captured ? 'captured' : 'authorized',
                'method' => 'upi',
            ]);
        }
        if (str_contains($request->url(), '/payment_links/plink_123')) {
            return Http::response([...$link, 'status' => 'paid', 'amount_paid' => 4250, 'payments' => [
                ['payment_id' => $belongsToInstallment ? 'pay_proof' : 'pay_other'],
            ]]);
        }

        return Http::response(['payment_links' => []]);
    });
    $staff = auth()->user();
    $trackingId = $this->postJson($this->paymentUrl)->assertOk()->json('payment.tracking_id');
    $proofUrl = $this->paymentUrl.'/proof';
    $proof = ['tracking_id' => $trackingId, 'payment_id' => 'pay_proof'];
    $privateLink = app(OrderTrackingService::class)->link($this->orderId);
    $headers = ['X-Order-Payment-Status' => '1'];

    $this->get($privateLink, $headers)->assertOk()->assertSee('/pay-order/')->assertDontSee('Order items');
    $this->get('/track-order/'.$this->orderId, $headers)->assertForbidden();
    $this->postJson($proofUrl, $proof)->assertConflict();
    $captured = true;
    $this->postJson($proofUrl, $proof)->assertUnprocessable();
    $this->assertDatabaseHas('order_payment_attempts', ['status' => 'pending', 'proof_verified_by' => null]);

    $belongsToInstallment = true;
    $this->postJson($proofUrl, $proof)->assertOk()->assertJsonPath('payment.status', 'paid');
    $this->postJson($proofUrl, $proof)->assertOk();
    $this->assertDatabaseHas('order_payment_attempts', ['status' => 'paid', 'proof_verified_by' => $staff->id]);
    $this->assertDatabaseCount('order_payment_events', 2);
    $this->getJson($this->ordersUrl)->assertOk()->assertJsonPath('orders.data.0.payment.receipts.0.proof_verified_by', $staff->name);
    $this->get($privateLink, $headers)->assertOk()->assertSee('Payment receipts')->assertSee($trackingId)->assertDontSee('https://rzp.io/i/test')->assertDontSee($staff->name);
});

it('stores payment proof privately without marking the installment paid', function (): void {
    $this->travelTo(Carbon::parse('2026-12-01 18:30:00', 'UTC'));
    Storage::fake('local');
    Http::fake(function (Request $request) {
        return $request->method() === 'POST'
            ? Http::response([...$this->link, 'reference_id' => $request['reference_id']])
            : Http::response(['payment_links' => []]);
    });
    $staff = auth()->user();
    $trackingId = $this->postJson($this->paymentUrl)->assertOk()->json('payment.tracking_id');
    $filesUrl = $this->paymentUrl.'/proof-files';
    $this->post($filesUrl, ['tracking_id' => $trackingId, 'proof' => UploadedFile::fake()->createWithContent('receipt.txt', 'Not a receipt')])
        ->assertUnprocessable()->assertJsonValidationErrors('proof');

    $pdf = '%PDF-1.4'."\n".'Payment receipt';
    $upload = UploadedFile::fake()->createWithContent('receipt-private.pdf', $pdf);
    $fileId = $this->post($filesUrl, ['tracking_id' => $trackingId, 'proof' => $upload])->assertCreated()->json('id');
    $proof = DB::table('order_payment_proof_files')->find($fileId);
    Storage::disk('local')->assertExists($proof->path);
    expect($proof->uploaded_by)->toBe($staff->id);
    $this->getJson($this->ordersUrl)->assertOk()
        ->assertJsonPath('orders.data.0.payment.status', 'pending')
        ->assertJsonPath('orders.data.0.payment.proof_options.0.files.0.filename', 'receipt-private.pdf')
        ->assertJsonPath('orders.data.0.payment.proof_options.0.files.0.uploaded_at', '2026-12-01T18:30:00.000000Z')
        ->assertJsonMissingPath('orders.data.0.payment.proof_options.0.files.0.path');
    $download = $this->get($filesUrl.'/'.$fileId)->assertOk()->assertDownload('payment-proof-'.$fileId.'.pdf');
    expect($download->streamedContent())->toBe($pdf);

    $other = Customer::factory()->create();
    $this->get('/api/v1/admin/orders/'.$other->id.'/'.$this->orderId.'/payment/proof-files/'.$fileId)->assertNotFound();
    $this->get(app(OrderTrackingService::class)->link($this->orderId))->assertOk()->assertDontSee('receipt-private.pdf');
});

it('tracks the first opening of a signed advance link and charges only the amount needed to reach the next milestone', function (): void {
    $link = $this->link;
    $links = 0;
    Http::fake(function (Request $request) use (&$link, &$links) {
        if ($request->method() !== 'POST') {
            return Http::response(['payment_links' => []]);
        }
        $links++;
        $link['id'] = 'plink_'.$links;
        $link['order_id'] = 'order_'.$links;
        $link['reference_id'] = $request['reference_id'];
        $link['amount'] = $request['amount'];

        return Http::response($link);
    });
    $first = ['advance_percent' => 20, 'amount_paise' => 850, 'request_id' => (string) Str::uuid()];
    $this->postJson($this->paymentUrl, [...$first, 'amount_paise' => 900])->assertUnprocessable();
    $shareLink = $this->postJson($this->paymentUrl, $first)->assertOk()
        ->assertJsonPath('payment.advance_percent', 20)->json('payment.share_url');
    $this->get(strtok($shareLink, '?'))->assertForbidden();
    $this->call('HEAD', $shareLink)->assertRedirect('https://rzp.io/i/test');
    $this->assertDatabaseHas('order_payment_attempts', ['opened_at' => null]);
    $this->get($shareLink)->assertRedirect('https://rzp.io/i/test');
    $openedAt = DB::table('order_payment_attempts')->value('opened_at');
    expect($openedAt)->not->toBeNull();
    $this->travel(5)->minutes();
    $this->get($shareLink)->assertRedirect('https://rzp.io/i/test');
    expect(DB::table('order_payment_attempts')->value('opened_at'))->toBe($openedAt);

    $sendWebhook = $this->sendWebhook;
    $sendWebhook('payment_link.paid', [
        'payment_link' => ['entity' => [...$link, 'status' => 'paid', 'amount_paid' => 850]],
        'payment' => ['entity' => ['id' => 'pay_advance', 'order_id' => 'order_1', 'amount' => 850, 'currency' => 'INR', 'captured' => true, 'status' => 'captured']],
    ], 'advance-paid')->assertNoContent();
    $this->get($shareLink)->assertRedirectContains('/track-order/');

    $this->postJson($this->paymentUrl, ['advance_percent' => 50, 'amount_paise' => 1275, 'request_id' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('payment.amount', 1275);
    $this->getJson($this->ordersUrl)->assertOk()->assertJsonPath('orders.data.0.order_mode', 'buy_now')
        ->assertJsonPath('orders.data.0.payment.paid_amount', 850);
});

it('reconciles a capture webhook with the gateway installment when the paid-link event has not arrived', function (): void {
    $link = $this->link;
    $payment = ['id' => 'pay_capture', 'order_id' => 'order_123', 'amount' => 4250, 'currency' => 'INR', 'captured' => true, 'status' => 'captured'];
    Http::fake(function (Request $request) use (&$link, $payment) {
        if ($request->method() === 'POST') {
            $link['reference_id'] = $request['reference_id'];

            return Http::response($link);
        }
        if (str_ends_with($request->url(), '/payments/pay_capture')) {
            return Http::response($payment);
        }
        if (str_ends_with($request->url(), '/payment_links/plink_123')) {
            return Http::response([...$link, 'status' => 'paid', 'amount_paid' => 4250, 'payments' => [['payment_id' => 'pay_capture']]]);
        }

        return Http::response(['payment_links' => []]);
    });
    $this->postJson($this->paymentUrl)->assertOk();
    $sendWebhook = $this->sendWebhook;
    $sendWebhook('payment.captured', ['payment' => ['entity' => $payment]], 'capture')->assertNoContent();
    $sendWebhook('payment.captured', ['payment' => ['entity' => $payment]], 'capture')->assertNoContent();
    $this->assertDatabaseCount('order_payment_events', 2);
    $this->getJson($this->ordersUrl)->assertOk()->assertJsonPath('orders.data.0.payment.paid_amount', 4250);
});

it('returns customers to a verified thank-you page with the remaining installment balance', function (): void {
    $link = $this->link;
    $returnUrl = null;
    $captured = false;
    $payment = ['id' => 'pay_return', 'order_id' => 'order_123', 'amount' => 2000, 'currency' => 'INR'];
    Http::fake(function (Request $request) use (&$link, &$returnUrl, &$captured, $payment) {
        if ($request->method() === 'POST') {
            $link['reference_id'] = $request['reference_id'];
            $link['amount'] = $request['amount'];
            $returnUrl = $request['callback_url'];
            expect($request['callback_method'])->toBe('get');

            return Http::response($link);
        }
        if (str_ends_with($request->url(), '/payments/pay_return')) {
            return Http::response([...$payment, 'captured' => $captured, 'status' => $captured ? 'captured' : 'authorized']);
        }
        if (str_ends_with($request->url(), '/payment_links/plink_123')) {
            return Http::response([...$link, 'status' => 'paid', 'amount_paid' => 2000, 'payments' => [['payment_id' => 'pay_return']]]);
        }

        return Http::response(['payment_links' => []]);
    });

    $reference = $this->postJson($this->paymentUrl, [
        'amount_paise' => 2000,
        'request_id' => (string) Str::uuid(),
    ])->assertOk()->json('payment.tracking_id');
    expect($returnUrl)->toContain('/payment/thank-you/'.$reference);
    $parameters = [
        'razorpay_payment_id' => 'pay_return',
        'razorpay_payment_link_id' => 'plink_123',
        'razorpay_payment_link_reference_id' => $reference,
        'razorpay_payment_link_status' => 'paid',
        'razorpay_signature' => hash_hmac('sha256', "plink_123|{$reference}|paid|pay_return", 'test-secret'),
    ];
    $this->get($returnUrl)->assertForbidden();
    $this->get($returnUrl.'?'.http_build_query([...$parameters, 'razorpay_payment_id' => 'pay_other']))->assertForbidden();
    Http::assertSentCount(2);

    $callback = $returnUrl.'?'.http_build_query($parameters);
    $this->get($callback)->assertOk()->assertSee('Verifying your payment')->assertDontSee('Thank you for your payment');
    $captured = true;
    $this->get($callback)->assertOk()->assertSee('Thank you for your payment')
        ->assertSee('₹20.00')->assertSee('₹22.50')->assertSee('Track your order');
    $this->get($callback)->assertOk()->assertSee('Thank you for your payment');
    $this->assertDatabaseCount('order_payment_events', 2);
    $this->getJson($this->ordersUrl)->assertOk()->assertJsonPath('orders.data.0.payment.paid_amount', 2000);
    Http::assertSentCount(5);
});

it('checks payment status without creating a new link and recovers a missed capture notification', function (): void {
    DB::table('admin_orders')->where('id', $this->orderId)->update(['status' => 'pending_payment', 'source' => 'website', 'payment_preference' => 'online']);
    $refreshUrl = $this->paymentUrl.'/status';
    $link = $this->link;
    $unavailable = false;
    Http::fake(function (Request $request) use (&$link, &$unavailable) {
        if ($unavailable) {
            return Http::failedConnection();
        }
        if ($request->method() === 'POST') {
            $link['reference_id'] = $request['reference_id'];

            return Http::response($link);
        }
        if (str_contains($request->url(), '/payments/pay_recovered')) {
            return Http::response([
                'id' => 'pay_recovered', 'order_id' => 'order_123', 'amount' => 4250,
                'currency' => 'INR', 'captured' => true, 'status' => 'captured', 'amount_refunded' => 0,
            ]);
        }
        if (str_contains($request->url(), '/payment_links/plink_123')) {
            return Http::response($link);
        }

        return Http::response(['payment_links' => []]);
    });
    $this->postJson($refreshUrl)->assertOk()->assertJsonPath('payment', null);
    $this->assertDatabaseCount('order_payment_attempts', 0);
    Http::assertNothingSent();
    $this->postJson($this->paymentUrl)->assertOk();
    $link = [...$link, 'status' => 'paid', 'amount_paid' => 4250, 'payments' => [['payment_id' => 'pay_recovered']]];
    $this->postJson($refreshUrl)->assertOk()->assertJsonPath('payment.status', 'paid')
        ->assertJsonPath('payment.status_details.can_pay', false);
    $this->assertDatabaseCount('order_payment_attempts', 1);
    expect(Http::recorded(fn (Request $request): bool => $request->method() === 'POST'))->toHaveCount(1);
    $this->assertDatabaseHas('admin_orders', ['id' => $this->orderId, 'status' => 'placed']);
    $this->assertDatabaseHas('admin_order_status_changes', ['order_id' => $this->orderId, 'status' => 'placed']);
    $unavailable = true;
    $this->postJson($refreshUrl)->assertStatus(502);
    $this->getJson($this->ordersUrl)->assertOk()->assertJsonPath('orders.data.0.payment.status', 'paid');
});

it('accepts a newer late authorization after a failed attempt without allowing a second collection', function (): void {
    $link = $this->link;
    Http::fake(function (Request $request) use (&$link) {
        if ($request->method() === 'POST') {
            $link['reference_id'] = $request['reference_id'];

            return Http::response($link);
        }

        return Http::response(['payment_links' => [$link]]);
    });
    $this->postJson($this->paymentUrl)->assertOk();
    $payment = ['id' => 'pay_late', 'order_id' => 'order_123', 'amount' => 4250, 'currency' => 'INR'];
    $sendWebhook = $this->sendWebhook;
    $sendWebhook('payment.failed', ['payment' => ['entity' => [...$payment, 'status' => 'failed']]], 'failed-late-auth', timestamp: 100)->assertNoContent();
    $sendWebhook('payment.authorized', ['payment' => ['entity' => [...$payment, 'status' => 'authorized']]], 'authorized-after-failure', timestamp: 101)->assertNoContent();
    $this->getJson($this->ordersUrl)->assertOk()->assertJsonPath('orders.data.0.payment.status', 'processing')
        ->assertJsonPath('orders.data.0.payment.status_details.can_pay', false)
        ->assertJsonPath('orders.data.0.payment.checkout_url', null);
    $this->postJson($this->paymentUrl, ['amount_paise' => 4250, 'request_id' => (string) Str::uuid()])->assertConflict();
    $this->assertDatabaseCount('order_payment_attempts', 1);
});

it('expires abandoned unpaid checkouts once and restores stock without creating payments', function (): void {
    $itemId = DB::table('admin_order_items')->where('order_id', $this->orderId)->value('item_id');
    $before = ItemDetail::findOrFail($itemId)->quantity;
    DB::table('admin_orders')->where('id', $this->orderId)->update([
        'status' => 'pending_payment', 'source' => 'website', 'payment_preference' => 'online',
        'created_at' => now('UTC')->subDays(9),
    ]);
    Http::fake();
    $service = app(OrderPaymentService::class);
    expect($service->expireUnpaidCheckouts())->toBe(1);
    expect($service->expireUnpaidCheckouts())->toBe(0);
    expect(ItemDetail::findOrFail($itemId)->quantity)->toBe($before + 1);
    $this->postJson($this->paymentUrl)->assertConflict();
    Http::assertNothingSent();
    $this->assertDatabaseCount('order_payment_attempts', 0);
});

it('does not release stock when a payment link is still active', function (): void {
    Http::fake(function (Request $request) {
        if ($request->method() === 'POST') {
            return Http::response([...$this->link, 'reference_id' => $request['reference_id']]);
        }
        if (str_contains($request->url(), '/payment_links/plink_123')) {
            return Http::response([...$this->link, 'reference_id' => DB::table('order_payment_attempts')->value('reference')]);
        }

        return Http::response(['payment_links' => []]);
    });
    $this->postJson($this->paymentUrl)->assertOk();
    DB::table('admin_orders')->where('id', $this->orderId)->update(['status' => 'pending_payment', 'created_at' => now('UTC')->subDays(9)]);
    expect(app(OrderPaymentService::class)->expireUnpaidCheckouts())->toBe(0);
    $this->assertDatabaseHas('admin_orders', ['id' => $this->orderId, 'status' => 'pending_payment']);
});
