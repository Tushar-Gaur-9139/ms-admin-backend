<?php

use App\Services\RazorpayGateway;

return [
    'default' => env('PAYMENT_GATEWAY'),
    'drivers' => ['razorpay' => RazorpayGateway::class],
    'razorpay' => [
        'key_id' => env('RAZORPAY_KEY_ID'),
        'key_secret' => env('RAZORPAY_KEY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
    ],
];
