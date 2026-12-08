<?php

use Illuminate\Support\Facades\Route;
use Modules\Webhook\Http\Controllers\WebhookDeliveryController;

Route::middleware(['auth:sanctum'])->prefix('v1/admin/webhook-deliveries')->group(function (): void {
    Route::get('', [WebhookDeliveryController::class, 'index'])->middleware('can:webhooks.view');
    Route::post('{id}/retry', [WebhookDeliveryController::class, 'retry'])->middleware('can:webhooks.retry');
});
