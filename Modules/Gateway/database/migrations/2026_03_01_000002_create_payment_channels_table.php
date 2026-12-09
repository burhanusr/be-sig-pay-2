<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('payment_channels')) {
            Schema::create('payment_channels', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->foreignUuid('payment_gateway_id')->constrained('payment_gateways')->cascadeOnDelete();
                $table->string('code', 100);
                $table->string('category', 30);
                $table->string('name', 150);
                $table->string('icon', 100);
                $table->unsignedBigInteger('min_amount')->default(0);
                $table->unsignedBigInteger('max_amount')->nullable();
                $table->unsignedInteger('default_expiry_minutes')->default(1440);
                $table->boolean('supports_cancel')->default(false);
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true)->index();
                $table->timestamps();

                $table->unique(['payment_gateway_id', 'code']);
            });

            return;
        }

        // Expand-phase compatibility while legacy Vendor's payment_channels table still exists.
        Schema::table('payment_channels', function (Blueprint $table) {
            if (Schema::hasColumn('payment_channels', 'payment_method_id')) {
                $table->uuid('payment_method_id')->nullable()->change();
            }

            $table->dropUnique(['code']);
            $table->string('code', 100)->change();

            $table->foreignUuid('payment_gateway_id')->nullable()->after('id')->constrained('payment_gateways')->cascadeOnDelete();
            $table->string('category', 30)->nullable()->after('code');
            $table->string('icon', 100)->nullable()->after('name');
            $table->unsignedBigInteger('min_amount')->default(0)->after('icon');
            $table->unsignedBigInteger('max_amount')->nullable()->after('min_amount');
            $table->unsignedInteger('default_expiry_minutes')->default(1440)->after('max_amount');
            $table->boolean('supports_cancel')->default(false)->after('default_expiry_minutes');

            $table->unique(['payment_gateway_id', 'code']);
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('payment_channels', 'payment_method_id')) {
            Schema::dropIfExists('payment_channels');

            return;
        }

        Schema::table('payment_channels', function (Blueprint $table) {
            $table->dropUnique(['payment_gateway_id', 'code']);
            $table->dropConstrainedForeignId('payment_gateway_id');
            $table->dropColumn([
                'category',
                'icon',
                'min_amount',
                'max_amount',
                'default_expiry_minutes',
                'supports_cancel',
            ]);
            $table->unique('code');
        });
    }
};
