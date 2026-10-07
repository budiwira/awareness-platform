<?php

namespace App\Services;

use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit\Audit;

class SubscriptionConversionService
{
    public function convert(Tenant $tenant, Package $package, User $actor): Subscription
    {
        $active = Subscription::where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->lockForUpdate()
            ->get();

        $trial = $active->firstWhere('kind', 'trial');

        foreach ($active as $subscription) {
            $updates = ['status' => 'cancelled'];
            if ($subscription->kind !== 'trial') {
                $updates['ends_at'] = now();
            }
            $subscription->update($updates);
        }

        $standard = Subscription::create([
            'tenant_id' => $tenant->id,
            'package_id' => $package->id,
            'kind' => 'standard',
            'status' => 'active',
            'started_at' => now(),
        ]);

        if ($trial !== null) {
            Audit::logForTenant($tenant->id, 'trial.converted', $trial, [
                'standard_subscription_id' => $standard->id,
                'package_id' => $package->id,
            ], $actor);
        }

        return $standard;
    }
}
