<?php

use Illuminate\Support\Facades\Route;
use Modules\Gateway\Http\Controllers\GatewayController;
use Modules\Gateway\Http\Controllers\PaymentChannelController;

Route::middleware(['auth:sanctum'])->prefix('v1/admin/gateways')->group(function () {
    Route::get('', [GatewayController::class, 'index'])->middleware('can:gateways.view');
    Route::get('{id}', [GatewayController::class, 'show'])->middleware('can:gateways.view');
    Route::put('{id}/status', [GatewayController::class, 'updateStatus'])->middleware('can:gateways.manage');
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/payment-channels')->group(function () {
    Route::get('', [PaymentChannelController::class, 'index'])->middleware('can:gateways.view');
    Route::put('{id}/status', [PaymentChannelController::class, 'updateStatus'])->middleware('can:gateways.manage');
});
