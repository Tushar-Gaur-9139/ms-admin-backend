<?php

use App\Http\Controllers\Api\AdminBrandController;
use App\Http\Controllers\Api\AdminCustomerController;
use App\Http\Controllers\Api\AdminInventoryController;
use App\Http\Controllers\Api\AdminOrderController;
use App\Http\Controllers\Api\AdminReportController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ContactInquiryController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\RoleManagementController;
use App\Http\Controllers\Api\StoreAuthController;
use App\Http\Controllers\Api\StoreCartController;
use App\Http\Controllers\Api\StoreCatalogController;
use App\Http\Controllers\Api\StoreOrderController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/payments/webhooks/{provider}', PaymentWebhookController::class)->where('provider', '[a-z0-9-]+');
    Route::get('/brand-logos/{filename}', [AdminBrandController::class, 'showLogo'])
        ->where('filename', '[A-Za-z0-9]{40}\.(png|jpe?g|webp)')
        ->name('brand-logos.show');
    Route::get('/catalog-images/{filename}', [AdminInventoryController::class, 'showCatalogImage'])
        ->where('filename', '[A-Za-z0-9]{40}\.(png|jpe?g|webp)')
        ->name('catalog-images.show');

    Route::prefix('auth')->group(function (): void {
        Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:25,1,auth:');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:25,1,auth:');
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:25,1,auth:');
        Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:25,1,auth:');

        Route::middleware(['auth:sanctum', 'throttle:300,1,general:'])->group(function (): void {
            Route::get('/me', [AuthController::class, 'currentUser']);
            Route::post('/logout', [AuthController::class, 'logout']);
        });
    });

    Route::prefix('store')->group(function (): void {
        Route::post('/auth/register', [StoreAuthController::class, 'register'])->middleware('throttle:25,1,auth:');
        Route::post('/auth/login', [StoreAuthController::class, 'login'])->middleware('throttle:25,1,auth:');
        Route::get('/auth/me', [StoreAuthController::class, 'currentUser'])->middleware('auth:sanctum');
        Route::put('/auth/me', [StoreAuthController::class, 'updateProfile'])->middleware(['auth:sanctum', 'throttle:60,1,general:']);
        Route::post('/auth/logout', [StoreAuthController::class, 'logout'])->middleware('auth:sanctum');
        Route::get('/orders', [StoreOrderController::class, 'index'])->middleware(['auth:sanctum', 'throttle:300,1,general:']);
        Route::post('/checkout', [StoreOrderController::class, 'checkout'])->middleware(['auth:sanctum', 'throttle:50,1,checkout:']);
        Route::get('/orders/{orderId}', [StoreOrderController::class, 'show'])->whereNumber('orderId')
            ->middleware(['auth:sanctum', 'signed:relative', 'throttle:300,1,general:'])->name('store.orders.show');
        Route::post('/orders/{orderId}/payment', [StoreOrderController::class, 'payment'])->whereNumber('orderId')
            ->middleware(['auth:sanctum', 'signed:relative', 'throttle:50,1,checkout:'])->name('store.orders.payment');
        Route::post('/contact', [ContactInquiryController::class, 'store'])->middleware('throttle:5,1,contact:');
        Route::get('/catalog', StoreCatalogController::class)->middleware('throttle:300,1,general:');
        Route::get('/catalog/{itemId}/quote', [StoreCatalogController::class, 'quote'])->whereNumber('itemId')
            ->middleware('throttle:300,1,general:');
        Route::middleware(['throttle:300,1,general:'])->prefix('cart')->group(function (): void {
            Route::get('/', [StoreCartController::class, 'index']);
            Route::post('/items', [StoreCartController::class, 'store']);
            Route::patch('/items/{itemId}', [StoreCartController::class, 'update'])->whereNumber('itemId');
            Route::delete('/items/{itemId}', [StoreCartController::class, 'destroy'])->whereNumber('itemId');
            Route::post('/merge', [StoreCartController::class, 'merge'])->middleware('auth:sanctum');
            Route::delete('/', [StoreCartController::class, 'clear']);
        });
        Route::post('/orders/{orderId}/payment/status', [StoreOrderController::class, 'refreshPayment'])->whereNumber('orderId')
            ->middleware(['auth:sanctum', 'signed:relative', 'throttle:30,1,payment-status:'])->name('store.orders.payment-status');
        Route::post('/customers/register', [StoreAuthController::class, 'register'])->middleware('throttle:25,1,auth:');
    });

    Route::middleware(['auth:sanctum', 'throttle:300,1,general:'])->prefix('admin')->group(function (): void {
        Route::get('/inquiries', [ContactInquiryController::class, 'index']);
        Route::patch('/inquiries/{id}/handled', [ContactInquiryController::class, 'handle'])->whereNumber('id');
        Route::get('/roles', [RoleManagementController::class, 'index']);
        Route::post('/roles', [RoleManagementController::class, 'store']);
        Route::put('/roles/{slug}', [RoleManagementController::class, 'update']);
        Route::delete('/roles/{slug}', [RoleManagementController::class, 'destroy']);

        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users', [AdminUserController::class, 'store']);
        Route::put('/users/{user}', [AdminUserController::class, 'update']);
        Route::patch('/users/{user}/role', [AdminUserController::class, 'assignRole']);
        Route::patch('/users/{user}/status', [AdminUserController::class, 'setStatus']);
        Route::delete('/users/{user}', [AdminUserController::class, 'destroy']);

        Route::get('/customers', [AdminCustomerController::class, 'index']);
        Route::post('/customers', [AdminCustomerController::class, 'store']);
        Route::post('/customers/bulk-import', [AdminCustomerController::class, 'bulkImport']);
        Route::post('/customers/bulk-delete', [AdminCustomerController::class, 'bulkDelete']);
        Route::get('/customers/{customer}', [AdminCustomerController::class, 'show']);
        Route::put('/customers/{customer}', [AdminCustomerController::class, 'update']);
        Route::patch('/customers/{customer}/status', [AdminCustomerController::class, 'setStatus']);
        Route::delete('/customers/{customer}', [AdminCustomerController::class, 'destroy']);

        Route::get('/reports/summary', [AdminReportController::class, 'summary']);

        Route::get('/orders/{customer}', [AdminOrderController::class, 'index']);
        Route::patch('/orders/{customer}/{orderId}/status', [AdminOrderController::class, 'updateStatus'])->whereNumber('orderId');
        Route::post('/orders/{customer}/{orderId}/payment', [AdminOrderController::class, 'preparePayment'])->whereNumber('orderId');
        Route::post('/orders/{customer}/{orderId}/payment/status', [AdminOrderController::class, 'refreshPayment'])->whereNumber('orderId')->middleware('throttle:30,1,payment-status:');
        Route::post('/orders/{customer}/{orderId}/payment/offline', [AdminOrderController::class, 'recordOfflinePayment'])->whereNumber('orderId');
        Route::post('/orders/{customer}/{orderId}/payment/proof', [AdminOrderController::class, 'verifyPaymentProof'])->whereNumber('orderId');
        Route::post('/orders/{customer}/{orderId}/payment/proof-files', [AdminOrderController::class, 'uploadPaymentProof'])->whereNumber('orderId');
        Route::get('/orders/{customer}/{orderId}/payment/proof-files/{proofId}', [AdminOrderController::class, 'downloadPaymentProof'])->whereNumber(['orderId', 'proofId']);
        Route::get('/orders/{customer}/cart', [AdminOrderController::class, 'cart']);
        Route::patch('/orders/{customer}/cart', [AdminOrderController::class, 'adjustCart']);
        Route::delete('/orders/{customer}/cart/{itemId}', [AdminOrderController::class, 'removeCartItem'])->whereNumber('itemId');
        Route::post('/orders/{customer}/checkout', [AdminOrderController::class, 'checkout']);

        // ── Brands & Models ──────────────────────────────────────────────────
        Route::get('/brands', [AdminBrandController::class, 'index']);
        Route::post('/brands', [AdminBrandController::class, 'store']);
        Route::put('/brands/{brand}', [AdminBrandController::class, 'update']);
        Route::delete('/brands/{brand}', [AdminBrandController::class, 'destroy']);
        Route::get('/brands/{brand}/models', [AdminBrandController::class, 'models']);
        Route::post('/brands/{brand}/models', [AdminBrandController::class, 'storeModel']);
        Route::get('/models', [AdminBrandController::class, 'modelRegistry']);
        Route::put('/models/{model}', [AdminBrandController::class, 'updateModel']);
        Route::delete('/models/{model}', [AdminBrandController::class, 'destroyModel']);

        // ── Spare Parts Inventory ────────────────────────────────────────────
        Route::get('/inventory', [AdminInventoryController::class, 'index']);
        Route::patch('/inventory/{item}/hero', [AdminInventoryController::class, 'setHero'])->whereNumber('item');
        Route::get('/inventory/products', [AdminInventoryController::class, 'products']);
        Route::post('/inventory/products', [AdminInventoryController::class, 'storeProduct']);
        Route::put('/inventory/products/{product}', [AdminInventoryController::class, 'updateProduct']);
        Route::delete('/inventory/products/{product}', [AdminInventoryController::class, 'destroyProduct']);
        Route::post('/inventory', [AdminInventoryController::class, 'store']);
        Route::get('/inventory/{item}', [AdminInventoryController::class, 'show']);
        Route::put('/inventory/{item}', [AdminInventoryController::class, 'update']);
        Route::patch('/inventory/{item}/stock', [AdminInventoryController::class, 'updateStock']);
        Route::post('/inventory/{item}/movements', [AdminInventoryController::class, 'recordMovement']);
        Route::delete('/inventory/{item}', [AdminInventoryController::class, 'destroy']);
    });
});
