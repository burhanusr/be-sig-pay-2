<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Auth\Database\Seeders\AuthDatabaseSeeder;
use Modules\Gateway\Database\Seeders\GatewayDatabaseSeeder;
use Modules\Payment\Database\Seeders\PaymentDatabaseSeeder;
use Modules\Tenant\Database\Seeders\TenantDatabaseSeeder;
use Modules\Webhook\Database\Seeders\WebhookDatabaseSeeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            AuthDatabaseSeeder::class,
            GatewayDatabaseSeeder::class,
            TenantDatabaseSeeder::class,
            PaymentDatabaseSeeder::class,
            WebhookDatabaseSeeder::class,
        ]);
    }
}
