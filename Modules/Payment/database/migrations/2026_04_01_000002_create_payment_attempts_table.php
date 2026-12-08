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
            $table->foreignUuid('vendor_account_id')->constrained('vendor_accounts')->restrictOnDelete();
            $table->foreignUuid('vendor_channel_id')->constrained('vendor_channels')->restrictOnDelete();
            $table->string('vendor_order_id', 32)->unique();
            $table->string('vendor_reference_id', 128)->nullable()->index();
            $table->string('payment_channel_code', 64);
            $table->unsignedBigInteger('amount');
            $table->string('status', 30)->default(PaymentAttemptStatus::PENDING->value);
            $table->string('instruction_type', 40)->nullable();
            $table->json('instruction_payload')->nullable();
            $table->json('vendor_raw_response')->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->string('failure_message', 500)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['payment_id', 'status'], 'payment_attempts_payment_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_attempts');
    }
};
