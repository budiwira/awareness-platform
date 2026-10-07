<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\User;

class TrialActivationService
{
    public function __construct(
        private TrialProvisioningService $provisioning,
        private TrialAuditLogger $audit,
    ) {}

    public function activate(User $user): bool
    {
        if ($user->tenant_id === null) {
            return false;
        }

        $subscription = Subscription::where('tenant_id', $user->tenant_id)
            ->where('kind', 'trial')
            ->lockForUpdate()
            ->first();

        if ($subscription === null || $subscription->status !== 'pending_verification') {
            return false;
        }

        $now = now();
        $subscription->update([
            'status' => 'active',
            'started_at' => $now,
            'ends_at' => $now->copy()->addDays($this->provisioning->durationDays()),
        ]);

        $this->audit->activated($user, $subscription);

        return true;
    }
}
