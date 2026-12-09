<?php

use Illuminate\Support\Facades\Route;
use Modules\Payment\Http\Controllers\AdminPaymentController;
use Modules\Payment\Http\Controllers\GatewayWebhookController;
use Modules\Payment\Http\Controllers\HostedCheckoutController;
use Modules\Payment\Http\Controllers\PaymentController;

Route::middleware(['auth:sanctum'])->prefix('v1/admin/payments')->group(function (): void {
    Route::get('', [AdminPaymentController::class, 'index'])->middleware('can:payments.view');
    Route::post('demo', [AdminPaymentController::class, 'createDemo'])->middleware('can:payments.create_demo');
    Route::get('{id}', [AdminPaymentController::class, 'show'])->middleware('can:payments.view');
    Route::post('{id}/sync', [AdminPaymentController::class, 'sync'])->middleware('can:payments.reconcile');
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/gateway-webhooks')->group(function (): void {
    Route::get('', [AdminPaymentController::class, 'gatewayWebhooks'])->middleware('can:payments.view');
});

Route::prefix('v1/payments')->middleware('tenant.signature')->group(function (): void {
    Route::post('/', [PaymentController::class, 'store']);
    Route::get('/{referenceId}', [PaymentController::class, 'show']);
    Route::post('/{referenceId}/cancel', [PaymentController::class, 'cancel']);
});

Route::prefix('v1/checkout')->middleware('throttle:60,1')->group(function (): void {
    Route::get('/{checkoutToken}', [HostedCheckoutController::class, 'show']);
    Route::post('/{checkoutToken}/channel', [HostedCheckoutController::class, 'selectChannel']);
    Route::post('/{checkoutToken}/cancel', [HostedCheckoutController::class, 'cancel']);
});

Route::prefix('v1/gateways')->group(function (): void {
    Route::post('/{gatewayCode}/webhook', [GatewayWebhookController::class, 'webhook']);
    Route::match(['get', 'post'], '/{gatewayCode}/redirect', [GatewayWebhookController::class, 'redirect']);
});
