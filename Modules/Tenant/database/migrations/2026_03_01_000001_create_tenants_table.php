<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 150);
            $table->string('app_id', 64)->unique();
            $table->string('environment', 20)->index();
            $table->foreignUuid('payment_gateway_id')
                ->constrained('payment_gateways')
                ->restrictOnDelete();
            $table->string('api_key', 64)->unique();
            $table->text('secret_key');
            $table->string('webhook_url', 2048)->nullable();
            $table->string('result_url', 2048)->nullable();
            $table->string('cancel_url', 2048)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
