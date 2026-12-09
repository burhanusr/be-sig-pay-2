<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Payment\Enums\GatewayWebhookProcessingStatus;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_webhooks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->string('gateway_code', 40)->index();
            $table->boolean('signature_valid')->default(false);
            $table->json('headers');
            $table->json('payload');
            $table->string('processing_status', 30)->default(GatewayWebhookProcessingStatus::IGNORED->value);
            $table->string('note', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_webhooks');
    }
};
