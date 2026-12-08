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
            $table->string('sandbox_api_key', 64)->unique();
            $table->text('sandbox_secret_key');
            $table->string('prod_api_key', 64)->unique();
            $table->text('prod_secret_key');
            $table->foreignUuid('sandbox_vendor_account_id')
                ->nullable()
                ->constrained('vendor_accounts')
                ->restrictOnDelete();
            $table->foreignUuid('prod_vendor_account_id')
                ->nullable()
                ->constrained('vendor_accounts')
                ->restrictOnDelete();
            $table->string('sandbox_webhook_url', 2048)->nullable();
            $table->string('prod_webhook_url', 2048)->nullable();
            $table->string('sandbox_default_redirect_url', 2048)->nullable();
            $table->string('prod_default_redirect_url', 2048)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
