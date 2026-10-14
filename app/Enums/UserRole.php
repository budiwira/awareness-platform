<?php

namespace App\Enums;

enum UserRole: string
{
    case SuperAdmin = 'super_admin';
    case TenantAdmin = 'tenant_admin';
    case User = 'user';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Platform Admin',
            self::TenantAdmin => 'Tenant Admin',
            self::User => 'Learner',
        };
    }
}
