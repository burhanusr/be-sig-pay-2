<?php

use Illuminate\Support\Facades\Route;
use Modules\Payment\Http\Controllers\AdminPaymentController;
use Modules\Payment\Http\Controllers\HostedCheckoutController;
use Modules\Payment\Http\Controllers\PaymentController;
use Modules\Payment\Http\Controllers\VendorCallbackController;

Route::middleware(['auth:sanctum'])->prefix('v1/admin/payments')->group(function (): void {
    Route::get('', [AdminPaymentController::class, 'index'])->middleware('can:payments.view');
    Route::post('demo', [AdminPaymentController::class, 'createDemo'])->middleware('can:payments.create_demo');
    Route::get('{id}', [AdminPaymentController::class, 'show'])->middleware('can:payments.view');
    Route::post('{id}/sync', [AdminPaymentController::class, 'sync'])->middleware('can:payments.reconcile');
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/vendor-callbacks')->group(function (): void {
    Route::get('', [AdminPaymentController::class, 'vendorCallbacks'])->middleware('can:payments.view');
});

Route::prefix('v1/payments')
    ->middleware('tenant.signature')
    ->group(function (): void {
        Route::post('/', [PaymentController::class, 'store']);
        Route::get('/{referenceId}', [PaymentController::class, 'show']);
        Route::post('/{referenceId}/cancel', [PaymentController::class, 'cancel']);
    });

Route::prefix('v1/checkout')
    ->middleware('throttle:60,1')
    ->group(function (): void {
        Route::get('/{checkoutToken}', [HostedCheckoutController::class, 'show']);
        Route::post('/{checkoutToken}/attempts', [HostedCheckoutController::class, 'selectChannel']);
        Route::post('/{checkoutToken}/simulate', [HostedCheckoutController::class, 'simulate']);
    });

Route::prefix('v1/callbacks/vendors')
    ->group(function (): void {
        Route::post('/{vendorCode}', [VendorCallbackController::class, 'handle']);
        Route::match(['get', 'post'], '/{vendorCode}/return', [VendorCallbackController::class, 'return']);
    });
