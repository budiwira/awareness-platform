<?php

namespace App\Support\Audit;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class Audit
{
    public static function log(string $action, ?Model $subject = null, array $properties = []): AuditLog
    {
        $request = request();
        $user = $request->user();

        return self::write($user, $action, $subject, $properties);
    }

    public static function logAs(User $actor, string $action, ?Model $subject = null, array $properties = []): AuditLog
    {
        return self::write($actor, $action, $subject, $properties);
    }

    public static function logForTenant(string $tenantId, string $action, ?Model $subject = null, array $properties = [], ?User $actor = null): AuditLog
    {
        return self::write($actor, $action, $subject, $properties, $tenantId);
    }

    private static function write(?User $actor, string $action, ?Model $subject, array $properties, ?string $tenantId = null): AuditLog
    {
        $request = request();

        return AuditLog::create([
            'tenant_id' => $tenantId ?? $actor?->tenant_id,
            'actor_user_id' => $actor?->id,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject ? (string) $subject->getKey() : null,
            'properties' => $properties !== [] ? $properties : null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? (string) substr((string) $request->userAgent(), 0, 500) : null,
            'created_at' => now(),
        ]);
    }
}
