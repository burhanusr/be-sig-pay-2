<?php

use Illuminate\Support\Facades\Route;
use Modules\Tenant\Http\Controllers\TenantController;

Route::middleware(['auth:sanctum'])->prefix('v1/admin/tenants')->group(function () {
    Route::get('', [TenantController::class, 'index'])->middleware('can:tenants.view');
    Route::post('', [TenantController::class, 'store'])->middleware('can:tenants.manage');
    Route::get('{id}', [TenantController::class, 'show'])->middleware('can:tenants.view');
    Route::put('{id}', [TenantController::class, 'update'])->middleware('can:tenants.manage');
    Route::put('{id}/status', [TenantController::class, 'updateStatus'])->middleware('can:tenants.manage');
    Route::post('{id}/rotate-keys', [TenantController::class, 'rotateKeys'])->middleware('can:tenants.manage');
});
