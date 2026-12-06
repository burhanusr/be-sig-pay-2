<?php

namespace Modules\Auth\Enums;

enum UserRole: string
{
    case SUPER_ADMIN = 'super_admin';
    case OPERATOR = 'operator';
    case VIEWER = 'viewer';

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::SUPER_ADMIN => self::allPermissions(),
            self::OPERATOR => [
                'tenants.view',
                'vendors.view',
                'payments.view',
                'payments.create_demo',
                'payments.reconcile',
                'webhooks.view',
                'webhooks.retry',
            ],
            self::VIEWER => [
                'tenants.view',
                'vendors.view',
                'payments.view',
                'webhooks.view',
            ],
        };
    }

    public function hasPermission(string $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /**
     * @return list<string>
     */
    public static function allPermissions(): array
    {
        return [
            'tenants.view',
            'tenants.manage',
            'vendors.view',
            'vendors.manage',
            'payments.view',
            'payments.create_demo',
            'payments.reconcile',
            'webhooks.view',
            'webhooks.retry',
        ];
    }
}
