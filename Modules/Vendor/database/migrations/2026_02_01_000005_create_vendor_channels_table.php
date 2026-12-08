<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_channels', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('vendor_id')->constrained('vendors')->restrictOnDelete();
            $table->foreignUuid('payment_channel_id')->constrained('payment_channels')->restrictOnDelete();
            $table->string('vendor_channel_code', 100);
            $table->unsignedBigInteger('min_amount')->default(0);
            $table->unsignedBigInteger('max_amount')->nullable();
            $table->unsignedInteger('default_expiry_minutes')->default(60);
            $table->boolean('supports_cancel')->default(false);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['vendor_id', 'payment_channel_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_channels');
    }
};
