<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCheckoutRequest;
use App\Models\User;
use App\Services\OrderPaymentService;
use App\Services\OrderTrackingService;
use App\Services\PaymentStatusDetails;
use App\Services\StoreCheckoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

class StoreOrderController extends Controller
{
    public function __construct(private OrderPaymentService $payments, private OrderTrackingService $tracking) {}

    public function checkout(StoreCheckoutRequest $request, StoreCheckoutService $checkout): JsonResponse
    {
        return $this->receipt($checkout->checkout($request->validated(), $request->user()));
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->canShop(), 403);
        $orders = DB::table('admin_orders')->where('customer_id', $user->customer_id)
            ->orderByDesc('id')->limit(50)->get();

        return response()->json(['orders' => $orders->map(fn (object $order): array => $this->receipt($order)->getData(true)['order'])], headers: ['Cache-Control' => 'no-store']);
    }

    public function show(int $orderId): JsonResponse
    {
        return $this->receipt($this->order($orderId));
    }

    public function payment(int $orderId): JsonResponse
    {
        $order = $this->order($orderId);

        return response()->json(['payment' => $this->payments->prepare($order->customer_id, $order->id)], headers: ['Cache-Control' => 'no-store']);
    }

    public function refreshPayment(int $orderId): JsonResponse
    {
        $order = $this->order($orderId);
        $this->payments->refreshStatus($order->customer_id, $order->id);

        return $this->receipt($order);
    }

    private function order(int $id): object
    {
        $user = request()->user();
        abort_unless($user instanceof User && $user->canShop(), 403);
        $order = DB::table('admin_orders')->where('customer_id', $user->customer_id)->find($id);
        abort_unless($order, 404);

        return $order;
    }

    private function receipt(object $order): JsonResponse
    {
        $items = DB::table('admin_order_items')->where('order_id', $order->id)
            ->get(['item_id', 'name', 'sku', 'quantity', 'unit_price']);
        $payment = $this->payments->summaries([$order->id])->get($order->id);
        if (in_array($order->status, ['checkout_expired', 'payment_review'], true)) {
            $payment ??= [];
            $payment['status_details'] = ['code' => $order->status, 'label' => $order->status === 'checkout_expired' ? 'Checkout expired' : 'Payment needs review', 'message' => 'This checkout cannot be fulfilled automatically.', 'next_action' => 'Contact support if money was debited. Do not pay this checkout again.', 'can_pay' => false];
        }
        $total = $items->sum(fn (object $item): int => (int) round((float) $item->unit_price * 100) * $item->quantity);

        return response()->json(['order' => [
            'id' => $order->id, 'source' => $order->source, 'order_mode' => $order->order_mode,
            'status' => $order->status, 'created_at' => Carbon::parse($order->created_at, 'UTC')->toISOString(),
            'items' => $items, 'total_paise' => $total,
            'payment_preference' => $order->payment_preference,
            'payment_status' => $payment['status'] ?? 'unpaid',
            'paid_paise' => $payment['paid_amount'] ?? 0,
            'balance_paise' => $payment['balance_due'] ?? $total,
            'refunded_paise' => $payment['refunded_amount'] ?? 0,
            'payment_details' => $payment['status_details'] ?? PaymentStatusDetails::forPayment(['status' => 'unpaid', 'balance_due' => $total]),
            'payment_activity' => $payment['activity'] ?? [],
            'refunds' => $payment['refunds'] ?? [],
            'delivery_address' => $order->delivery_address ? json_decode($order->delivery_address, true) : null,
            'tracking_url' => $this->tracking->link($order->id),
            'timeline' => $this->tracking->timeline($order, $this->tracking->histories([$order->id])->get($order->id, collect())),
            'receipt_url' => URL::signedRoute('store.orders.show', ['orderId' => $order->id], absolute: false),
            'payment_url' => URL::signedRoute('store.orders.payment', ['orderId' => $order->id], absolute: false),
            'payment_status_url' => URL::signedRoute('store.orders.payment-status', ['orderId' => $order->id], absolute: false),
        ]], headers: ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
