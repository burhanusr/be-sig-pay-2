<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Payment\Enums\CallbackProcessingStatus;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_callbacks', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('vendor_code', 40)->index();
            $table->foreignUuid('vendor_account_id')->nullable()->constrained('vendor_accounts')->nullOnDelete();
            $table->foreignUuid('payment_attempt_id')->nullable()->constrained('payment_attempts')->nullOnDelete();
            $table->string('vendor_order_id', 64)->nullable()->index();
            $table->string('vendor_reference_id', 128)->nullable();
            $table->json('headers')->nullable();
            $table->json('payload')->nullable();
            $table->boolean('signature_valid')->default(false);
            $table->string('processing_status', 30)->default(CallbackProcessingStatus::RECEIVED->value);
            $table->string('error_message', 500)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_callbacks');
    }
};
