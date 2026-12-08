<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('vendor_id')->constrained('vendors')->restrictOnDelete();
            $table->string('name', 150);
            $table->string('environment', 30)->index();
            $table->text('credentials');
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->index(['vendor_id', 'environment']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_accounts');
    }
};
