<?php

use Illuminate\Support\Facades\Route;
use Modules\Vendor\Http\Controllers\PaymentChannelController;
use Modules\Vendor\Http\Controllers\PaymentMethodController;
use Modules\Vendor\Http\Controllers\VendorAccountController;
use Modules\Vendor\Http\Controllers\VendorChannelController;
use Modules\Vendor\Http\Controllers\VendorController;

Route::middleware(['auth:sanctum'])->prefix('v1/admin/vendors')->group(function () {
    Route::get('', [VendorController::class, 'index'])->middleware('can:vendors.view');
    Route::get('{id}', [VendorController::class, 'show'])->middleware('can:vendors.view');
    Route::put('{id}/status', [VendorController::class, 'updateStatus'])->middleware('can:vendors.manage');
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/vendor-accounts')->group(function () {
    Route::get('', [VendorAccountController::class, 'index'])->middleware('can:vendors.view');
    Route::post('', [VendorAccountController::class, 'store'])->middleware('can:vendors.manage');
    Route::get('{id}', [VendorAccountController::class, 'show'])->middleware('can:vendors.view');
    Route::put('{id}', [VendorAccountController::class, 'update'])->middleware('can:vendors.manage');
    Route::put('{id}/status', [VendorAccountController::class, 'updateStatus'])->middleware('can:vendors.manage');
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/payment-methods')->group(function () {
    Route::get('', [PaymentMethodController::class, 'index'])->middleware('can:vendors.view');
    Route::put('{id}', [PaymentMethodController::class, 'update'])->middleware('can:vendors.manage');
    Route::put('{id}/status', [PaymentMethodController::class, 'updateStatus'])->middleware('can:vendors.manage');
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/payment-channels')->group(function () {
    Route::get('', [PaymentChannelController::class, 'index'])->middleware('can:vendors.view');
    Route::put('{id}', [PaymentChannelController::class, 'update'])->middleware('can:vendors.manage');
    Route::put('{id}/status', [PaymentChannelController::class, 'updateStatus'])->middleware('can:vendors.manage');
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/vendor-channels')->group(function () {
    Route::get('', [VendorChannelController::class, 'index'])->middleware('can:vendors.view');
    Route::put('{id}', [VendorChannelController::class, 'update'])->middleware('can:vendors.manage');
    Route::put('{id}/status', [VendorChannelController::class, 'updateStatus'])->middleware('can:vendors.manage');
});
