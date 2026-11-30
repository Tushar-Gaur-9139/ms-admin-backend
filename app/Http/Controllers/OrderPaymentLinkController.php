<?php

namespace App\Http\Controllers;

use App\Services\OrderPaymentService;
use App\Services\OrderTrackingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OrderPaymentLinkController extends Controller
{
    public function __invoke(Request $request, string $reference, OrderPaymentService $payments, OrderTrackingService $tracking): RedirectResponse
    {
        return redirect()->away($payments->openLink($reference, $tracking, recordVisit: $request->isMethod('GET')), 302, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
