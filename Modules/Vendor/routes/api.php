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
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/vendor-accounts')->group(function () {
    Route::get('', [VendorAccountController::class, 'index'])->middleware('can:vendors.view');
    Route::get('{id}', [VendorAccountController::class, 'show'])->middleware('can:vendors.view');
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/payment-methods')->group(function () {
    Route::get('', [PaymentMethodController::class, 'index'])->middleware('can:vendors.view');
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/payment-channels')->group(function () {
    Route::get('', [PaymentChannelController::class, 'index'])->middleware('can:vendors.view');
});

Route::middleware(['auth:sanctum'])->prefix('v1/admin/vendor-channels')->group(function () {
    Route::get('', [VendorChannelController::class, 'index'])->middleware('can:vendors.view');
});
