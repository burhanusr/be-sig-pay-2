<?php

namespace Modules\Tenant\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use Modules\Gateway\Enums\Environment;
use Modules\Gateway\Models\PaymentGateway;
use Modules\Tenant\Models\Tenant;

class TenantDatabaseSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (!app()->environment(['local', 'testing', 'staging'])) {
            return;
        }

        $e2payGateway = PaymentGateway::query()
            ->where('code', 'e2pay_default')
            ->first();

        if (!$e2payGateway) {
            return;
        }

        Tenant::query()->firstOrCreate(
            [
                'app_id' => 'sig-connect',
            ],
            [
                'name' => 'SIG Connect',
                'environment' => Environment::SANDBOX,
                'payment_gateway_id' => $e2payGateway->id,
                'api_key' => 'sig_'.Str::random(32),
                'secret_key' => 'sk_'.Str::random(48),
                'is_active' => true,
            ],
        );
    }
}
