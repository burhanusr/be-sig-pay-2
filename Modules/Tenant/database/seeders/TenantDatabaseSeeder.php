<?php

namespace Modules\Tenant\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Modules\Tenant\Models\Tenant;
use Modules\Vendor\Enums\VendorEnvironment;
use Modules\Vendor\Models\VendorAccount;

class TenantDatabaseSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing', 'staging'])) {
            return;
        }

        $simulatorAccount = VendorAccount::query()
            ->where('name', 'SIG Pay Simulator Default')
            ->where('environment', VendorEnvironment::SANDBOX->value)
            ->first();

        Tenant::query()->firstOrCreate(
            ['app_id' => 'sig-demo'],
            [
                'name' => 'SIG Demo Tenant',
                'sandbox_api_key' => 'pk_sbx_'.Str::random(32),
                'sandbox_secret_key' => 'sk_sbx_'.Str::random(48),
                'prod_api_key' => 'pk_live_'.Str::random(32),
                'prod_secret_key' => 'sk_live_'.Str::random(48),
                'sandbox_vendor_account_id' => $simulatorAccount?->id,
                'is_active' => true,
            ],
        );
    }
}
