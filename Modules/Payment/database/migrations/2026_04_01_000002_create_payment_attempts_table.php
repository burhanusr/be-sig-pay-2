<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Payment\Enums\PaymentAttemptStatus;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('payment_id')->constrained('payments')->restrictOnDelete();
            $table->foreignUuid('payment_gateway_id')->constrained('payment_gateways')->restrictOnDelete();
            $table->foreignUuid('payment_channel_id')->constrained('payment_channels')->restrictOnDelete();
            $table->string('gateway_order_id', 32)->unique();
            $table->string('gateway_reference_id', 128)->nullable()->index();
            $table->string('channel_code', 64);
            $table->unsignedBigInteger('amount');
            $table->string('currency', 3)->default('IDR');
            $table->string('status', 30)->default(PaymentAttemptStatus::PENDING->value);
            $table->string('instruction_type', 40);
            $table->json('instruction_payload');
            $table->json('raw_gateway_response')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['payment_id', 'status'], 'payment_attempts_payment_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_attempts');
    }
};
