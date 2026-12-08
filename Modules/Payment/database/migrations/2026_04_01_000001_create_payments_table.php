<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Payment\Enums\PaymentAnomalyFlag;
use Modules\Payment\Enums\PaymentStatus;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->restrictOnDelete();
            $table->string('environment', 20);
            $table->string('reference_id', 40)->unique();
            $table->string('external_order_id', 128)->index();
            $table->string('idempotency_key', 128);
            $table->string('checkout_token', 64)->unique();
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3)->default('IDR');
            $table->string('status', 30)->default(PaymentStatus::PENDING->value);
            $table->string('anomaly_flag', 50)->default(PaymentAnomalyFlag::NONE->value);
            $table->string('payment_channel_code', 64)->nullable();
            $table->string('customer_name', 255);
            $table->string('customer_email', 255);
            $table->string('customer_phone', 32)->nullable();
            $table->string('description', 500)->nullable();
            $table->string('redirect_url', 2048)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'environment', 'idempotency_key'], 'payments_tenant_env_idempotency_unique');
            $table->index(['tenant_id', 'environment', 'status'], 'payments_tenant_env_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
