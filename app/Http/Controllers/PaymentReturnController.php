<?php

namespace App\Http\Controllers;

use App\Services\OrderPaymentService;
use App\Services\OrderTrackingService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PaymentReturnController extends Controller
{
    public function __invoke(Request $request, string $reference, OrderPaymentService $payments, OrderTrackingService $tracking): Response
    {
        $payment = $payments->paymentReturn($reference, $request);

        return response()->view('orders.payment-thank-you', [
            'payment' => $payment,
            'trackingUrl' => $tracking->link($payment['order_id']),
        ], headers: [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
