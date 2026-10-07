<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit\Audit;

class TrialAuditLogger
{
    public function provisioned(Tenant $tenant, Subscription $subscription): void
    {
        Audit::logForTenant($tenant->id, 'trial.provisioned', $subscription, [
            'package_id' => $subscription->package_id,
        ]);
    }

    public function activated(User $actor, Subscription $subscription): void
    {
        Audit::logForTenant($subscription->tenant_id, 'trial.activated', $subscription, [
            'started_at' => $subscription->started_at?->toIso8601String(),
            'ends_at' => $subscription->ends_at?->toIso8601String(),
        ], $actor);
    }
}
