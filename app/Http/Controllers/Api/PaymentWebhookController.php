<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OrderPaymentService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, OrderPaymentService $payments): Response
    {
        $payments->webhook($provider, $request);

        return response()->noContent();
    }
}
