<?php

use App\Http\Controllers\OrderPaymentLinkController;
use App\Http\Controllers\OrderTrackingController;
use App\Http\Controllers\PaymentReturnController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/track-order/{orderId}', OrderTrackingController::class)
    ->whereNumber('orderId')->middleware(['signed:relative', 'throttle:30,1'])->name('orders.track');

Route::get('/pay-order/{reference}', OrderPaymentLinkController::class)
    ->where('reference', 'mse_[a-f0-9-]{36}')->middleware(['signed:relative', 'throttle:30,1'])->name('orders.open-payment');

Route::get('/payment/thank-you/{reference}', PaymentReturnController::class)
    ->where('reference', 'mse_[a-f0-9-]{36}')->middleware('throttle:30,1')->name('orders.payment-return');
