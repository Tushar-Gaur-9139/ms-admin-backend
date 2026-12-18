<?php

namespace App\Http\Controllers;

use App\Services\OrderPaymentService;
use App\Services\OrderTrackingService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class OrderTrackingController extends Controller
{
    public function __invoke(Request $request, int $orderId, OrderTrackingService $tracking, OrderPaymentService $payments): Response
    {
        $order = DB::table('admin_orders')->select(['id', 'status', 'tracking_number', 'created_at', 'source', 'payment_preference'])->find($orderId);
        abort_unless($order, 404);
        $payment = $payments->summaries([$orderId])->get($orderId);
        $headers = ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'Vary' => 'X-Order-Payment-Status'];
        if ($request->header('X-Order-Payment-Status') === '1') {
            return response()->view('orders.payment-status', ['payment' => $payment], headers: $headers);
        }
        $timeline = $tracking->timeline($order, $tracking->histories([$orderId])->get($orderId, collect()));
        $items = DB::table('admin_order_items')->where('order_id', $orderId)->orderBy('id')->get(['name', 'sku', 'quantity']);

        return response()->view('orders.track', [
            'order' => $order,
            'stages' => OrderTrackingService::STAGES,
            'timeline' => $timeline->keyBy('status'),
            'items' => $items,
            'payment' => $payment,
        ], headers: $headers);
    }
}
