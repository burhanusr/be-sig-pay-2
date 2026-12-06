<?php

namespace Modules\Auth\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Auth\Enums\UserRole;
use Modules\Auth\Models\User;

class AuthDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $accounts = [
            [
                'email' => 'admin@sigpay.id',
                'name' => 'Super Admin SIG Pay',
                'password' => 'Admin@123!',
                'role' => UserRole::SUPER_ADMIN,
            ],
            [
                'email' => 'operator@sigpay.id',
                'name' => 'Payment Operator',
                'password' => 'Operator@123!',
                'role' => UserRole::OPERATOR,
            ],
            [
                'email' => 'viewer@sigpay.id',
                'name' => 'Audit Viewer',
                'password' => 'Viewer@123!',
                'role' => UserRole::VIEWER,
            ],
        ];

        foreach ($accounts as $account) {
            User::updateOrCreate(
                ['email' => $account['email']],
                [
                    'name' => $account['name'],
                    'password' => $account['password'],
                    'role' => $account['role'],
                    'is_active' => true,
                    'auth_provider' => 'local_rbac',
                ],
            );
        }
    }
}
